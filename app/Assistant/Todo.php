<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use App\Console\Posting;
use App\Console\State;
use Discord\Discord;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * `/todo`: asks the console to note a request, and tells where it was asked how it goes.
 *
 * The bot only passes it on: the console decides who may ask, how often and what becomes of it, and the
 * bot never changes a request's status. The replies are fixed texts: nothing the console says is shown.
 * The request's own words are never logged.
 */
final class Todo
{
    /** What the console takes of a request. */
    public const int MAX_TEXT = 2000;

    /** The repositories a request can be for, as the console knows them. */
    public const array REPOS = ['banana-game', 'datanana-api', 'datanana-fe', 'discord-bot', 'ops', 'tracker'];

    public const string NOT_AVAILABLE = 'Not available.';

    private const string NOT_ADDED = ' Nothing was added.';

    /** What each status says when it changes, by the console's name for it. */
    private const array STATUSES = [
        'clarify' => 'needs clarification.',
        'running' => 'is being worked on.',
        'waiting-sky' => 'is waiting on Sky on the DTD.',
        'done' => 'is done.',
        'rejected' => 'was rejected.',
        'failed' => 'failed.',
    ];

    private bool $polling = false;

    /**
     * @param \Closure(string, string, array<string, mixed>=): void $log
     */
    public function __construct(
        private readonly Client $client,
        private readonly State $state,
        private readonly Discord $discord,
        private readonly \Closure $log,
    ) {
    }

    /**
     * Adds a request. Resolves with the text to answer with; it never rejects.
     *
     * @param string $id What makes it the same request when asked again: the interaction's ID.
     *
     * @return PromiseInterface<string>
     */
    public function add(string $id, string $userId, ?string $channelId, string $text, ?string $repo): PromiseInterface
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
            return resolve('A request needs between 1 and ' . self::MAX_TEXT . ' characters.' . self::NOT_ADDED);
        }

        $body = ['discord_message_id' => $id, 'author_id' => $userId, 'source' => 'slash', 'text' => $text];

        if ($channelId !== null) {
            $body['channel_id'] = $channelId;
        }

        if ($repo !== null && in_array($repo, self::REPOS, true)) {
            $body['repo'] = $repo;
        }

        // The interaction's ID is the same request: asking again after a timeout is safe.
        $send = fn () => $this->client->post('/hmac/requests', $body);

        return $send()
            ->catch(fn (Throwable $e) => $e instanceof ConsoleUnreachableException ? $send() : throw $e)
            ->then(fn (array $answer) => $this->added($answer), function (Throwable $e) {
                if ($e instanceof ConsoleUnreachableException) {
                    return 'The console is not reachable.' . self::NOT_ADDED;
                }

                ($this->log)('warning', 'Could not add a request: ' . $e->getMessage());

                return 'The console failed on that request.' . self::NOT_ADDED;
            });
    }

    /**
     * @param array{status: int, body: array<string, mixed>} $answer
     */
    private function added(array $answer): string
    {
        $code = $answer['body']['code'] ?? null;
        $publicId = $answer['body']['public_id'] ?? null;

        if ($answer['status'] === 200 && is_string($publicId) && preg_match('/^R-\d+$/', $publicId) === 1) {
            if (($answer['body']['over_cap'] ?? false) === true) {
                return "Added {$publicId}. Over today's limit: it waits for tomorrow.";
            }

            return "Added {$publicId}. Not started: an agent picks it up by hand for now.";
        }

        return match (true) {
            $answer['status'] === 403 => self::NOT_AVAILABLE,
            $answer['status'] === 429 => 'Too many requests today, try again tomorrow.' . self::NOT_ADDED,
            $answer['status'] === 503 && $code === 'paused' => 'Paused by Sky.' . self::NOT_ADDED,
            $answer['status'] === 400 => 'The console refused that request.' . self::NOT_ADDED,
            default => 'The console failed on that request.' . self::NOT_ADDED,
        };
    }

    /**
     * Posts the status changes since the last poll where the requests were asked. One poll at a time; it never rejects.
     *
     * The first time ever, nothing is posted: the bot starts from the changes that exist now.
     *
     * @return PromiseInterface<null>
     */
    public function poll(): PromiseInterface
    {
        if ($this->polling) {
            return resolve(null);
        }

        $this->polling = true;

        $cursor = $this->state->cursor();

        return ($cursor === null ? $this->latest() : $this->fetch($cursor))
            // An unreachable console is logged once by the client, when it goes down.
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->finally(function () {
                $this->polling = false;
            })
            ->then(fn () => null);
    }

    /**
     * Where the console's changes are now, to start from there.
     *
     * @return PromiseInterface<null>
     */
    private function latest(): PromiseInterface
    {
        return $this->client->get('/hmac/requests?since=latest')->then(function (array $answer) {
            $cursor = $answer['body']['cursor'] ?? null;

            if ($answer['status'] !== 200 || ! is_int($cursor)) {
                ($this->log)('warning', "Could not read the requests' status changes: HTTP status {$answer['status']}");

                return null;
            }

            $this->state->setCursor($cursor);

            return null;
        });
    }

    /**
     * @return PromiseInterface<null>
     */
    private function fetch(int $since): PromiseInterface
    {
        return $this->client->get("/hmac/requests?since={$since}")->then(function (array $answer) use ($since) {
            $cursor = $answer['body']['cursor'] ?? null;

            if ($answer['status'] !== 200 || ! is_int($cursor)) {
                ($this->log)('warning', "Could not read the requests' status changes: HTTP status {$answer['status']}");

                return null;
            }

            $changes = array_values(array_filter((array) ($answer['body']['changes'] ?? []), is_array(...)));

            // One after the other. The cursor moves past a change once it is posted: one that can't be is tried again.
            $chain = resolve(true);

            foreach ($changes as $change) {
                $chain = $chain->then(fn (bool $ok) => $ok ? $this->tell($change) : false);
            }

            return $chain->then(function (bool $ok) use ($cursor, $since, $changes) {
                if (! $ok) {
                    return null;
                }

                $this->state->setCursor($cursor);

                return $cursor > $since && count($changes) > 0 ? $this->fetch($cursor) : null;
            });
        });
    }

    /**
     * Posts one status change, and moves the cursor past it.
     *
     * @param array<string, mixed> $change
     *
     * @return PromiseInterface<bool> Whether it is done with: posted, or nothing to post.
     */
    private function tell(array $change): PromiseInterface
    {
        $event = $change['event_id'] ?? null;
        $done = fn () => $this->moveOn($event);
        $status = $change['status'] ?? null;
        $publicId = $change['public_id'] ?? null;

        // The first change of a request is "open": the bot already answered it.
        if (! is_int($event) || ! is_string($status) || ! isset(self::STATUSES[$status]) || ! is_string($publicId) || preg_match('/^R-\d+$/', $publicId) !== 1) {
            return resolve($done());
        }

        $text = "{$publicId} " . self::STATUSES[$status];
        $url = $change['pr_url'] ?? null;

        // A request waiting on Sky has no link: it is a shared channel, and Sky answers on the DTD.
        if ($status !== 'waiting-sky' && is_string($url) && preg_match('~^https://github\.com/[\w.-]+/[\w.-]+/pull/\d+$~', $url) === 1) {
            $text .= " PR: {$url}";
        }

        $authorId = is_string($change['author_id'] ?? null) ? $change['author_id'] : null;
        $channelId = is_string($change['channel_id'] ?? null) ? $change['channel_id'] : null;
        $channel = $channelId === null ? null : $this->discord->getChannel($channelId);
        $where = $channel !== null ? resolve($channel) : ($authorId === null ? null : Posting::dm($this->discord, $authorId));

        if ($where === null) {
            ($this->log)('warning', "Could not tell where {$publicId} was asked.");

            return resolve($done());
        }

        return $where
            ->then(fn ($channel) => $channel->sendMessage(Posting::builder($this->discord, $text)))
            ->then($done, function (Throwable $e) use ($publicId) {
                ($this->log)('warning', "Could not post the status of {$publicId}: " . $e->getMessage());

                return false;
            });
    }

    private function moveOn(mixed $event): bool
    {
        if (is_int($event)) {
            $this->state->setCursor($event);
        }

        return true;
    }
}
