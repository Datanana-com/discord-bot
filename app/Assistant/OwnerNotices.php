<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use App\Console\Posting;
use App\Console\Settings;
use App\Console\State;
use Discord\Discord;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * Sends the owner a short notice that an agent asked the console for, in a direct message.
 *
 * The console decides whether, and when, a notice goes out (its limits, quiet hours and kill switch are its own): the
 * bot only lists what is ready, posts it and says it did. Four things are fixed here and nothing the console sends
 * can change them: the only recipient is the one person who may relay, which {@see Settings::owner()} works out
 * from the allowlist and a notice never names; the message is a DM and nothing else, with no mention parsed from it;
 * the only link is a console page's `#poke-N` address (the daily digest has none of its own, only one per ask line); and it asks for nothing: what the owner replies is an
 * ordinary DM, and the relay's rules for answering it are the same as for any other.
 *
 * It is delivered at least once, and repeated at most once: the notice's number is kept in the state file right after
 * the DM is sent and before the console is told, so the one case that repeats it is the bot stopping between those
 * two lines. A notice that is lost is the worse failure. The logs hold the notice's number, never its words.
 */
final class OwnerNotices
{
    /** What the console takes of a notice. */
    private const int MAX_TEXT = 400;

    /** What the console takes of a digest: up to three asks, each with its own link, so it is longer than a notice. */
    private const int MAX_DIGEST = 600;

    /** The link a digest puts at the end of each ask line; the same address a notice may link to. */
    private const string DIGEST_LINK = '~ https://[A-Za-z0-9.-]+(?::\d{1,5})?/#poke-\d{1,6}(?=\n)~';

    /** A digest without those links: the header, up to three asks and how many wait behind them. */
    private const string DIGEST_SHAPE = '~\ASky asks:\n(?:poke \d{1,6}: [^\n]{1,80}\n){0,3}\d{1,6} waiting behind\.\z~u';

    /** A console from before notices answers one of these to the list: that is "no notices", not a failure. */
    private const array NOT_THERE = [403, 404, 501];

    /** The only address a notice may link to: a page of the console's, and the number of the poke on it. */
    private const string LINK = '~^https://[A-Za-z0-9.-]+(?::\d{1,5})?/#poke-\d{1,6}\z~';

    /** The notice's one link is the console's `url`: a link of its own in the words would be a second one. */
    private const string LINK_IN_TEXT = '~https?://|www\.|discord\.gg|//\S~i';

    /** @var array<int, true> The notices held back because there is no one person to send them to, so that it is logged once. */
    private array $withheld = [];

    private bool $polling = false;

    /**
     * @param \Closure(string, string, array<string, mixed>=): void $log Logs a message at a level, with context.
     */
    public function __construct(
        private readonly Client $client,
        private readonly Settings $settings,
        private readonly State $state,
        private readonly Discord $discord,
        private readonly \Closure $log,
    ) {
    }

    /**
     * Posts what the console has ready. One poll at a time; it never rejects.
     *
     * @return PromiseInterface<null>
     */
    public function deliver(): PromiseInterface
    {
        if ($this->polling) {
            return resolve(null);
        }

        $this->polling = true;

        return $this->client->get('/hmac/notices?pending=1')
            ->then(function (array $answer) {
                if (in_array($answer['status'], self::NOT_THERE, true)) {
                    return null;
                }

                if ($answer['status'] !== 200) {
                    ($this->log)('warning', "Could not list the notices to post: HTTP status {$answer['status']}");

                    return null;
                }

                // One after the other, so that they come in the order they were made.
                $chain = resolve(null);

                foreach ((array) ($answer['body']['notices'] ?? []) as $row) {
                    if (is_array($row)) {
                        $chain = $chain->then(fn () => $this->post($row));
                    }
                }

                return $chain;
            })
            // An unreachable console is logged once by the client, when it goes down.
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->catch(function (Throwable $e) {
                ($this->log)('warning', 'Could not post the notices: ' . $e->getMessage());
            })
            ->finally(function () {
                $this->polling = false;
            })
            ->then(fn () => null);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return PromiseInterface<null>
     */
    private function post(array $row): PromiseInterface
    {
        $id = $row['id'] ?? null;
        $text = $row['text'] ?? null;
        $url = $row['url'] ?? null;
        $lane = $row['lane'] ?? null;
        // The console names the lane: when it does, that decides, whatever the words look like. A console from before
        // the lane field is told by the shape of the digest instead.
        $digest = is_string($text) && (is_string($lane) ? $lane === 'digest' : ($row['poke'] ?? null) === 0 && self::isDigest($text));

        if ($digest) {
            // The digest carries its own links, one per ask, so it has no console link of its own: the generic one
            // (`#poke-0`) points at nothing.
            $url = null;
        }

        if (! is_int($id) || ! is_string($text) || trim($text) === '' || mb_strlen($text) > ($digest ? self::MAX_DIGEST : self::MAX_TEXT) || preg_match(self::LINK_IN_TEXT, $digest ? self::withoutAskLinks($text) : $text) === 1 || (! $digest && (! is_string($url) || preg_match(self::LINK, $url) !== 1))) {
            ($this->log)('warning', 'The console listed a notice that cannot be posted.');

            return resolve(null);
        }

        // Sent before, and only the acknowledgement was lost: never send it again.
        if ($this->state->noticePosted($id)) {
            return $this->acknowledge($id);
        }

        // Re-read at every poll, never taken from the notice: nobody is guessed at, so a list of no one or of several holds it.
        $owner = $this->settings->owner();

        if ($owner === null) {
            if (! isset($this->withheld[$id])) {
                $this->withheld[$id] = true;
                $this->withheld = array_slice($this->withheld, -200, preserve_keys: true);
                ($this->log)('warning', "Held back notice {$id}: there is not exactly one person to send it to.", ['notice' => $id]);
            }

            return resolve(null);
        }

        $link = $digest ? '' : "{$url}\n";
        $content = "Notice from the Assistant: {$text}\n{$link}This is only a notice. Nothing you write back to it approves anything.";

        return Posting::dm($this->discord, $owner)
            ->then(fn ($channel) => $channel->sendMessage(Posting::builder($this->discord, $content)))
            ->then(
                function () use ($id) {
                    // Before the acknowledgement: the console may be down for it, and the bot may stop meanwhile.
                    $this->state->markNoticePosted($id);
                    ($this->log)('info', 'Sent an owner notice', ['notice' => $id]);

                    return $this->acknowledge($id);
                },
                function (Throwable $e) use ($id) {
                    // Left as it is: the next poll lists it again.
                    ($this->log)('warning', "Could not send notice {$id}: " . $e->getMessage());
                },
            );
    }

    /**
     * Whether a notice without a lane is the daily digest, told by what only the digest looks like: poke 0 (checked
     * by the caller) and exactly its text, with links on the ask lines only.
     */
    private static function isDigest(string $text): bool
    {
        $bare = self::withoutAskLinks($text);

        return preg_match(self::DIGEST_SHAPE, $bare) === 1 && preg_match(self::LINK_IN_TEXT, $bare) !== 1;
    }

    /** A digest's words without the one link each ask line ends in: what is left must hold no link at all. */
    private static function withoutAskLinks(string $text): string
    {
        return preg_replace(self::DIGEST_LINK, '', $text) ?? $text;
    }

    /**
     * @return PromiseInterface<null>
     */
    private function acknowledge(int $id): PromiseInterface
    {
        return $this->client->post('/hmac/notices/ack', ['id' => $id])
            ->then(function (array $answer) use ($id) {
                if ($answer['status'] === 200 || $answer['status'] === 404) {
                    $this->state->forgetNoticePosted($id);

                    return;
                }

                ($this->log)('warning', "Could not acknowledge notice {$id}: HTTP status {$answer['status']}");
            })
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->then(fn () => null);
    }
}
