<?php

declare(strict_types=1);

namespace App\Playtest;

use Closure;

final class ChannelReader
{
    private const string API = 'https://discord.com/api/v10';

    private const string NAME = 'buddy-playtest';

    private const int PAGE = 100;

    private const int MAX_PAGES = 5;

    private const int TEXT_MAX = 4000;

    private const int TRIES = 3;

    private const int LONGEST_WAIT_SECONDS = 10;

    private const int TEXT_CHANNEL = 0;

    private const int PUBLIC_THREAD = 11;

    private const array WRITTEN_BY_A_PERSON = [0, 19];

    private const string SNOWFLAKE = '~^\d{15,22}\z~';

    private const int DISCORD_EPOCH_MS = 1420070400000;

    private const int SETTLE_MS = 10000;

    /**
     * @param Closure(string, list<string>): array{status: int, body: string} $get
     * @param list<string> $staffIds
     * @param ?Closure(float): void $wait
     */
    public function __construct(
        private readonly string $token,
        private readonly Closure $get,
        private readonly array $staffIds = [],
        private readonly string $ownerId = '',
        private readonly ?int $nowMs = null,
        private readonly ?Closure $wait = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function read(string $channelId, string $after): array
    {
        if ($channelId !== '' && preg_match(self::SNOWFLAKE, $channelId) !== 1) {
            return ['enabled' => true, 'error' => 'bad_channel_id'];
        }

        if ($this->token === '') {
            return $channelId === '' ? ['enabled' => false, 'reason' => 'no bot token'] : ['enabled' => true, 'error' => 'no_token'];
        }

        if ($channelId === '') {
            $found = $this->find();

            if (isset($found['reason'])) {
                return ['enabled' => false, 'reason' => $found['reason']];
            }

            $channelId = $found['id'];
            $guildId = $found['guild_id'];
        } else {
            $channel = $this->ask("/channels/{$channelId}");

            if (isset($channel['error'])) {
                return ['enabled' => true, 'error' => $channel['error']];
            }

            $guildId = (string) ($channel['guild_id'] ?? '');
        }

        return $this->collect($channelId, $guildId, preg_match(self::SNOWFLAKE, $after) === 1 ? $after : '0');
    }

    /**
     * @return array{id: string, guild_id: string}|array{reason: string}
     */
    private function find(): array
    {
        if (preg_match(self::SNOWFLAKE, $this->ownerId) !== 1) {
            return ['reason' => 'channel not found: SKY_DISCORD_ID is empty, so our own server cannot be told apart'];
        }

        $guilds = $this->ask('/users/@me/guilds');

        if (isset($guilds['error'])) {
            return ['reason' => "channel lookup failed: {$guilds['error']}"];
        }

        $hits = [];

        foreach ($guilds as $guild) {
            $channels = $this->ask("/guilds/{$guild['id']}/channels");

            if (isset($channels['error'])) {
                return ['reason' => "channel lookup failed: {$channels['error']}"];
            }

            $named = array_values(array_filter($channels, fn (array $c) => ($c['type'] ?? -1) === self::TEXT_CHANNEL && ($c['name'] ?? '') === self::NAME));

            if ($named === []) {
                continue;
            }

            $owner = $this->ask("/guilds/{$guild['id']}/members/{$this->ownerId}");

            if (($owner['error'] ?? '') === 'http_404') {
                continue;
            }

            if (isset($owner['error'])) {
                return ['reason' => "channel lookup failed: {$owner['error']}"];
            }

            foreach ($named as $channel) {
                $hits[] = ['id' => (string) $channel['id'], 'guild_id' => (string) $guild['id']];
            }
        }

        if (count($hits) === 1) {
            return $hits[0];
        }

        return ['reason' => $hits === [] ? 'channel not found: no text channel named ' . self::NAME : 'channel not found: more than one channel named ' . self::NAME];
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(string $channelId, string $guildId, string $after): array
    {
        $threads = $this->threads($channelId, $guildId, $after);

        if (isset($threads['error'])) {
            return ['enabled' => true, 'error' => $threads['error']];
        }

        $now = $this->nowMs ?? (int) (microtime(true) * 1000);
        $bound = ($now - self::SETTLE_MS - self::DISCORD_EPOCH_MS) << 22;
        $cursor = (int) $after;
        $ceiling = null;
        $messages = [];
        $written = 0;
        $blank = 0;

        foreach ([null, ...$threads] as $thread) {
            $from = $after;

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $source = $thread ?? $channelId;
                $rows = $this->ask("/channels/{$source}/messages?after={$from}&limit=" . self::PAGE);

                if (($rows['error'] ?? '') === 'http_404' && $thread !== null) {
                    break;
                }

                if (isset($rows['error'])) {
                    return ['enabled' => true, 'error' => $rows['error']];
                }

                usort($rows, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

                foreach ($rows as $row) {
                    $from = (string) $row['id'];

                    if ((int) $from > $bound) {
                        continue;
                    }

                    $cursor = max($cursor, (int) $from);

                    if (! in_array($row['type'] ?? 0, self::WRITTEN_BY_A_PERSON, true) || ($row['author']['bot'] ?? false)) {
                        continue;
                    }

                    $message = $this->message($row, $thread);
                    $written++;
                    $blank += (int) ($message['text'] === '' && $message['attachments'] === 0 && ($row['sticker_items'] ?? []) === []);
                    $messages[] = $message;
                }

                if (count($rows) < self::PAGE) {
                    break;
                }

                if ($page === self::MAX_PAGES - 1) {
                    $ceiling = min($ceiling ?? (int) $from, (int) $from);
                }
            }
        }

        if ($written > 0 && $blank === $written) {
            return ['enabled' => true, 'error' => 'content_hidden'];
        }

        if ($ceiling !== null) {
            $cursor = $ceiling;
            $messages = array_values(array_filter($messages, fn (array $m) => (int) $m['id'] <= $ceiling));
        }

        usort($messages, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

        return [
            'enabled' => true,
            'channel_id' => $channelId,
            'guild_id' => $guildId,
            'cursor' => (string) $cursor,
            'has_more' => $ceiling !== null,
            'messages' => $messages,
        ];
    }

    /**
     * The channel's public threads, open and archived, that may hold something written after $after.
     *
     * @return list<string>|array{error: string}
     */
    private function threads(string $channelId, string $guildId, string $after): array
    {
        $active = $this->ask("/guilds/{$guildId}/threads/active");

        if (isset($active['error'])) {
            return ['error' => $active['error']];
        }

        $found = [];
        $keep = function (array $thread) use (&$found, $channelId, $after): void {
            $last = $thread['last_message_id'] ?? null;

            if (($thread['type'] ?? 0) === self::PUBLIC_THREAD && ($thread['parent_id'] ?? '') === $channelId && ($last === null || (int) $last > (int) $after)) {
                $found[(string) $thread['id']] = true;
            }
        };

        array_map($keep, $active['threads'] ?? []);

        $since = $after === '0' ? 0 : intdiv(((int) $after >> 22) + self::DISCORD_EPOCH_MS, 1000);
        $before = '';

        do {
            $archived = $this->ask("/channels/{$channelId}/threads/archived/public?limit=" . self::PAGE . $before);

            if (isset($archived['error'])) {
                return ['error' => $archived['error']];
            }

            $older = false;
            $stamp = '';

            foreach ($archived['threads'] ?? [] as $thread) {
                $stamp = (string) ($thread['thread_metadata']['archive_timestamp'] ?? '');
                $older = (int) strtotime($stamp) < $since;

                if ($older) {
                    break;
                }

                $keep($thread);
            }

            $before = '&before=' . rawurlencode($stamp);
        } while (! $older && $stamp !== '' && ($archived['has_more'] ?? false));

        return array_map('strval', array_keys($found));
    }

    /**
     * A message in a thread that answers nothing answers the message the thread hangs on, which has the thread's own ID.
     *
     * @param array<string, mixed> $row
     *
     * @return array{id: string, at: string, text: string, staff: bool, attachments: int, reply_to: ?string, thread_id: ?string}
     */
    private function message(array $row, ?string $threadId): array
    {
        return [
            'id' => (string) $row['id'],
            'at' => (string) ($row['timestamp'] ?? ''),
            'text' => mb_substr((string) ($row['content'] ?? ''), 0, self::TEXT_MAX),
            'staff' => in_array((string) ($row['author']['id'] ?? ''), $this->staffIds, true),
            'attachments' => count($row['attachments'] ?? []),
            'reply_to' => isset($row['message_reference']['message_id']) ? (string) $row['message_reference']['message_id'] : $threadId,
            'thread_id' => $threadId,
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function ask(string $path): array
    {
        for ($try = 1; ; $try++) {
            $answer = ($this->get)(self::API . $path, [
                "Authorization: Bot {$this->token}",
                'User-Agent: DiscordBot (https://discord.com, 1.0)',
            ]);
            $body = json_decode($answer['body'], true);

            if ($answer['status'] !== 429 || $try === self::TRIES) {
                break;
            }

            $seconds = min((float) ($body['retry_after'] ?? 1), self::LONGEST_WAIT_SECONDS);
            ($this->wait ?? fn (float $s) => usleep((int) ($s * 1_000_000)))($seconds);
        }

        if ($answer['status'] !== 200) {
            return ['error' => "http_{$answer['status']}"];
        }

        return is_array($body) ? $body : ['error' => 'bad_answer'];
    }
}
