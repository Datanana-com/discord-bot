<?php

declare(strict_types=1);

namespace App\Playtest;

use Closure;

final class ChannelReader
{
    private const string API = 'https://discord.com/api/v10';

    private const int PAGE = 100;

    private const int MAX_PAGES = 5;

    private const int TEXT_MAX = 4000;

    private const array WRITTEN_BY_A_PERSON = [0, 19];

    private const string SNOWFLAKE = '~^\d{15,22}\z~';

    /**
     * @param Closure(string, list<string>): array{status: int, body: string} $get
     * @param list<string> $staffIds
     */
    public function __construct(
        private readonly string $token,
        private readonly Closure $get,
        private readonly array $staffIds = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function read(string $channelId, string $after): array
    {
        if ($channelId === '') {
            return ['enabled' => false];
        }

        if (preg_match(self::SNOWFLAKE, $channelId) !== 1) {
            return ['enabled' => true, 'error' => 'bad_channel_id'];
        }

        if ($this->token === '') {
            return ['enabled' => true, 'error' => 'no_token'];
        }

        $channel = $this->ask("/channels/{$channelId}");

        if (isset($channel['error'])) {
            return ['enabled' => true, 'error' => $channel['error']];
        }

        $cursor = preg_match(self::SNOWFLAKE, $after) === 1 ? $after : '0';
        $messages = [];
        $written = 0;
        $blank = 0;
        $more = false;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $rows = $this->ask("/channels/{$channelId}/messages?after={$cursor}&limit=" . self::PAGE);

            if (isset($rows['error'])) {
                return ['enabled' => true, 'error' => $rows['error']];
            }

            usort($rows, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

            foreach ($rows as $row) {
                $cursor = (string) $row['id'];

                if (! in_array($row['type'] ?? 0, self::WRITTEN_BY_A_PERSON, true) || ($row['author']['bot'] ?? false)) {
                    continue;
                }

                $message = $this->message($row);
                $written++;
                $blank += (int) ($message['text'] === '' && $message['attachments'] === 0 && ($row['sticker_items'] ?? []) === []);
                $messages[] = $message;
            }

            $more = count($rows) === self::PAGE;

            if (! $more) {
                break;
            }
        }

        if ($written > 0 && $blank === $written) {
            return ['enabled' => true, 'error' => 'content_hidden'];
        }

        return [
            'enabled' => true,
            'channel_id' => $channelId,
            'guild_id' => (string) ($channel['guild_id'] ?? ''),
            'cursor' => $cursor,
            'has_more' => $more,
            'messages' => $messages,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, at: string, text: string, staff: bool, attachments: int, reply_to: ?string}
     */
    private function message(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'at' => (string) ($row['timestamp'] ?? ''),
            'text' => mb_substr((string) ($row['content'] ?? ''), 0, self::TEXT_MAX),
            'staff' => in_array((string) ($row['author']['id'] ?? ''), $this->staffIds, true),
            'attachments' => count($row['attachments'] ?? []),
            'reply_to' => isset($row['message_reference']['message_id']) ? (string) $row['message_reference']['message_id'] : null,
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function ask(string $path): array
    {
        $answer = ($this->get)(self::API . $path, [
            "Authorization: Bot {$this->token}",
            'User-Agent: DiscordBot (https://discord.com, 1.0)',
        ]);

        if ($answer['status'] !== 200) {
            return ['error' => "http_{$answer['status']}"];
        }

        $body = json_decode($answer['body'], true);

        return is_array($body) ? $body : ['error' => 'bad_answer'];
    }
}
