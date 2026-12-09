<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use Closure;
use DateTimeImmutable;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;

use function React\Promise\resolve;

/**
 * Lists what a person wrote to the bot in a DM that is not on the to-do list, and files the ones a human picks.
 *
 * Reading only: Discord is asked for the channel and for messages, nothing is ever posted to it. What the
 * messages say is data: it is never run, never sent to Claude, and never logged (ids and lengths only).
 */
final class Backfill
{
    public const int MAX_PAGES = 50;

    public const int MAX_STATUS_PAGES = 200;

    public const int PREVIEW = 100;

    private const string BUG_WORDS = '/\b(bug|bugs|broken|breaks?|crash(?:es|ed)?|error|errors|glitch|stuck|freez\w*|fix|fixes|todo|to-do|doesn\'?t|does not|didn\'?t|can\'?t|cannot|won\'?t|not working|isn\'?t working|wrong|missing|fails?|failed)\b/iu';

    private const string ASK_WORDS = '/\b(add|should|could you|please|need|needs|want|feature|idea|would be nice|make it|change)\b/iu';

    private const int DISCORD_EPOCH_MS = 1420070400000;

    /**
     * @param Closure(string, string, array<string, mixed>=): void $log
     */
    public function __construct(
        private readonly Client $console,
        private readonly DmHistory $history,
        private readonly Closure $log,
    ) {
    }

    /**
     * Finds the messages of one person in a window of time that nobody filed.
     *
     * @param string $who The person's Discord ID or their label on the console's allowlist.
     *
     * @return PromiseInterface<array{person: string, channel: string, read: int, filed: int, rows: list<array{id: string, at: string, length: int, likely: bool, preview: string}>}>
     */
    public function scan(string $who, DateTimeImmutable $since, DateTimeImmutable $until, bool $all = false): PromiseInterface
    {
        return $this->person($who)->then(function (string $person) use ($since, $until, $all) {
            return $this->history->channel($person)->then(function (string $channel) use ($person, $since, $until, $all) {
                return $this->filedIds()->then(function (array $filed) use ($person, $channel, $since, $until, $all) {
                    return $this->read($channel, $person, $since, $until)->then(function (array $messages) use ($person, $channel, $filed, $all) {
                        $rows = [];

                        foreach ($messages as $message) {
                            if (isset($filed[$message['id']])) {
                                continue;
                            }

                            $likely = self::likely($message['text']);

                            if ($all || $likely) {
                                $rows[] = [
                                    'id' => $message['id'],
                                    'at' => $message['at'],
                                    'length' => mb_strlen($message['text']),
                                    'likely' => $likely,
                                    'preview' => self::preview($message['text']),
                                ];
                            }
                        }

                        ($this->log)('info', 'Read the DM history', ['messages' => count($messages), 'listed' => count($rows)]);

                        return ['person' => $person, 'channel' => $channel, 'read' => count($messages), 'filed' => count(array_filter($messages, fn (array $m) => isset($filed[$m['id']]))), 'rows' => $rows];
                    });
                });
            });
        });
    }

    /**
     * Files the given messages of one person, the way /todo does: the same console route, source "dm", the message's ID as the key.
     *
     * @param list<string> $ids
     *
     * @return PromiseInterface<list<array{id: string, result: string}>> One line for each ID, in order; it never files one that is not the person's own, or that is not text.
     */
    public function file(string $who, array $ids): PromiseInterface
    {
        return $this->person($who)->then(function (string $person) use ($ids) {
            return $this->history->channel($person)->then(function (string $channel) use ($person, $ids) {
                $chain = resolve([]);

                foreach ($ids as $id) {
                    $chain = $chain->then(fn (array $done) => $this->fileOne($channel, $person, $id)->then(function (string $result) use ($done, $id) {
                        $done[] = ['id' => $id, 'result' => $result];

                        return $done;
                    }));
                }

                return $chain;
            });
        });
    }

    /**
     * @return PromiseInterface<string>
     */
    private function person(string $who): PromiseInterface
    {
        return $this->console->get('/hmac/config?since=0')->then(function (array $answer) use ($who) {
            if ($answer['status'] !== 200) {
                throw new RuntimeException("The console's settings could not be read: HTTP status {$answer['status']}.");
            }

            foreach ((array) ($answer['body']['allowlist'] ?? []) as $entry) {
                if (! is_array($entry) || ! is_string($entry['discord_id'] ?? null)) {
                    continue;
                }

                $names = [$entry['discord_id'], mb_strtolower((string) ($entry['label'] ?? ''))];

                if (! in_array(mb_strtolower($who), $names, true)) {
                    continue;
                }

                if (! in_array('todo', array_filter((array) ($entry['scopes'] ?? []), is_string(...)), true)) {
                    throw new RuntimeException('That person has no scope todo on the console.');
                }

                return $entry['discord_id'];
            }

            throw new RuntimeException('That person is not on the console allowlist.');
        });
    }

    /**
     * @return PromiseInterface<array<string, true>> The IDs of the messages that already have a request, whatever its status.
     */
    private function filedIds(int $since = 0, int $page = 0, array $found = []): PromiseInterface
    {
        return $this->console->get("/hmac/requests?since={$since}")->then(function (array $answer) use ($since, $page, $found) {
            $cursor = $answer['body']['cursor'] ?? null;

            if ($answer['status'] !== 200 || ! is_int($cursor)) {
                throw new RuntimeException("The console's requests could not be read: HTTP status {$answer['status']}.");
            }

            $changes = array_filter((array) ($answer['body']['changes'] ?? []), is_array(...));

            foreach ($changes as $change) {
                if (is_string($change['discord_message_id'] ?? null)) {
                    $found[$change['discord_message_id']] = true;
                }
            }

            if ($cursor <= $since || $changes === []) {
                return $found;
            }

            if ($page + 1 >= self::MAX_STATUS_PAGES) {
                throw new RuntimeException('The console has more status changes than can be read.');
            }

            return $this->filedIds($cursor, $page + 1, $found);
        });
    }

    /**
     * @return PromiseInterface<list<array{id: string, at: string, text: string}>>
     */
    private function read(string $channel, string $person, DateTimeImmutable $since, DateTimeImmutable $until, ?string $before = null, int $page = 0, array $found = []): PromiseInterface
    {
        return $this->history->page($channel, $before)->then(function (array $messages) use ($channel, $person, $since, $until, $page, $found) {
            $oldest = null;

            foreach ($messages as $message) {
                $id = $message['id'] ?? null;

                if (! is_string($id) || preg_match('/^\d{15,22}$/', $id) !== 1) {
                    continue;
                }

                $oldest = $id;
                $time = self::timeOf($id);

                if ($time < $since || $time >= $until || ($message['author']['id'] ?? null) !== $person) {
                    continue;
                }

                $text = is_string($message['content'] ?? null) ? trim($message['content']) : '';

                if ($text !== '' && ! str_starts_with($text, '/')) {
                    $found[] = ['id' => $id, 'at' => $time->format('Y-m-d H:i'), 'text' => $text];
                }
            }

            if ($oldest === null || count($messages) < DmHistory::PAGE || self::timeOf($oldest) < $since) {
                return $found;
            }

            if ($page + 1 >= self::MAX_PAGES) {
                throw new RuntimeException('The window holds ' . self::MAX_PAGES * DmHistory::PAGE . ' messages or more: use a shorter one.');
            }

            return $this->read($channel, $person, $since, $until, $oldest, $page + 1, $found);
        });
    }

    /**
     * @return PromiseInterface<string>
     */
    private function fileOne(string $channel, string $person, string $id): PromiseInterface
    {
        if (preg_match('/^\d{15,22}$/', $id) !== 1) {
            return resolve('refused: not a message ID');
        }

        return $this->history->message($channel, $id)->then(function (array $message) use ($channel, $person, $id) {
            $text = is_string($message['content'] ?? null) ? trim($message['content']) : '';

            if (($message['author']['id'] ?? null) !== $person || ($message['id'] ?? null) !== $id) {
                return resolve('refused: not a message of that person in this DM');
            }

            if ($text === '' || mb_strlen($text) > Todo::MAX_TEXT) {
                return resolve('refused: no text, or longer than ' . Todo::MAX_TEXT . ' characters');
            }

            $body = ['discord_message_id' => $id, 'author_id' => $person, 'channel_id' => $channel, 'source' => 'dm', 'text' => $text];

            if (preg_match(self::BUG_WORDS, $text) === 1) {
                $body['kind'] = 'bug';
            }

            return $this->console->post('/hmac/requests', $body)->then(function (array $answer) use ($text) {
                $publicId = $answer['body']['public_id'] ?? null;

                if ($answer['status'] === 200 && is_string($publicId) && preg_match('/^R-\d+$/', $publicId) === 1) {
                    ($this->log)('info', 'Filed a request from the DM history', ['characters' => mb_strlen($text)]);

                    return $publicId . (($answer['body']['duplicate'] ?? false) === true ? ' (was filed before)' : '') . (($answer['body']['over_cap'] ?? false) === true ? ' (over the day\'s limit: it waits for tomorrow)' : '');
                }

                return "refused: the console answered HTTP status {$answer['status']}" . (is_string($answer['body']['code'] ?? null) ? " ({$answer['body']['code']})" : '');
            });
        })->catch(function (Throwable $e) {
            ($this->log)('warning', 'Could not file a message from the DM history: ' . $e->getMessage());

            return 'failed: ' . $e->getMessage();
        });
    }

    public static function likely(string $text): bool
    {
        return preg_match(self::BUG_WORDS, $text) === 1 || preg_match(self::ASK_WORDS, $text) === 1;
    }

    public static function preview(string $text): string
    {
        $flat = preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? '';

        return mb_substr(trim($flat), 0, self::PREVIEW);
    }

    private static function timeOf(string $snowflake): DateTimeImmutable
    {
        $ms = ((int) $snowflake >> 22) + self::DISCORD_EPOCH_MS;

        return (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new \DateTimeZone('UTC'));
    }
}
