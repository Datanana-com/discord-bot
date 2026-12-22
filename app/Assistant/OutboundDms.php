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
 * Sends a direct message that the Assistant asked the console for, to the one person it names, after a preview.
 *
 * The console decides whether a message goes out (its switch, its allowlist, the preview and the one-time code, its
 * limits): the bot lists what it was handed, posts it and says what Discord answered. Four things are fixed here, so
 * that nothing the console sends can change them:
 *  - the recipient has to be on the allowlist the bot last got, with the scope `dm_out`, at the moment of sending;
 *  - the text is posted exactly as it came: the console also sends its SHA-256, and a text that does not match it is
 *    not posted;
 *  - the message is a DM and nothing else, with no mention parsed from it, and at most one picture (a PNG the console
 *    sends along, such as the chart of a report): one that is not a PNG is left out and the words still go;
 *  - it is sent at most once. The console hands a message out once (it marks it as taken before the bot sees it), and
 *    the bot never tries a message again: one that fails is reported as failed. What the console is told is the ID
 *    Discord gave the message; that ID is kept in the state file until the console has it, so that a console that was
 *    down for the answer is told later and the message is not sent again.
 *
 * What the person replies is an ordinary DM, handled like any other (see {@see Relay}): only someone with role sky and
 * the scope relay is relayed to the Assistant, so anyone else's reply goes to the bot's own chat.
 *
 * The logs hold the message's number, never its words.
 */
final class OutboundDms
{
    /** What the console takes of a message: one Discord message. */
    private const int MAX_TEXT = 2000;

    private const string PNG_START = "\x89PNG\r\n\x1a\n";

    /** A console from before outbound DMs answers one of these to the list: that is "nothing to send", not a failure. */
    private const array NOT_THERE = [403, 404, 501];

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
        private readonly ?Relay $relay = null,
    ) {
    }

    /**
     * Tells the console about what was sent, then sends what the console has ready. One poll at a time; it never rejects.
     *
     * @return PromiseInterface<null>
     */
    public function deliver(): PromiseInterface
    {
        if ($this->polling) {
            return resolve(null);
        }

        $this->polling = true;

        return $this->acknowledgeSent()
            ->then(fn () => $this->client->get('/hmac/outdm?pending=1'))
            ->then(function (array $answer) {
                if (in_array($answer['status'], self::NOT_THERE, true)) {
                    return null;
                }

                if ($answer['status'] !== 200) {
                    ($this->log)('warning', "Could not list the outbound DMs to send: HTTP status {$answer['status']}");

                    return null;
                }

                // One after the other, so that they go in the order they were confirmed.
                $chain = resolve(null);

                foreach ((array) ($answer['body']['dms'] ?? []) as $row) {
                    if (is_array($row)) {
                        $chain = $chain->then(fn () => $this->send($row));
                    }
                }

                return $chain;
            })
            // An unreachable console is logged once by the client, when it goes down.
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->catch(function (Throwable $e) {
                ($this->log)('warning', 'Could not send the outbound DMs: ' . $e->getMessage());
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
    private function send(array $row): PromiseInterface
    {
        $id = $row['id'] ?? null;
        $recipient = $row['to_id'] ?? null;
        $text = $row['text'] ?? null;
        $hash = $row['text_hash'] ?? null;

        if (! is_int($id)) {
            ($this->log)('warning', 'The console listed an outbound DM that cannot be sent.');

            return resolve(null);
        }

        // Sent before, and only the acknowledgement was lost: never send it again.
        if (isset($this->state->dmsSent()[$id])) {
            return resolve(null);
        }

        if (! is_string($recipient) || ! is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_TEXT || ! is_string($hash)) {
            return $this->refuse($id, 'refused', 'is not in a shape that can be sent');
        }

        if (! hash_equals($hash, hash('sha256', $text))) {
            return $this->refuse($id, 'text_mismatch', 'is not the text that was confirmed');
        }

        if (! $this->settings->mayMessage($recipient)) {
            return $this->refuse($id, 'recipient_not_allowed', 'is for someone the allowlist does not let it send to');
        }

        $message = Posting::builder($this->discord, $text);

        if (isset($row['png'])) {
            $png = is_string($row['png']) ? base64_decode($row['png'], true) : false;

            if (is_string($png) && str_starts_with($png, self::PNG_START)) {
                $message->addFileFromContent('chart.png', $png);
            } else {
                ($this->log)('warning', "Outbound DM {$id} came with a picture that is not a PNG: sent without it.", ['dm' => $id]);
            }
        }

        return Posting::dm($this->discord, $recipient)
            ->then(fn ($channel) => $channel->sendMessage($message))
            ->then(
                function ($message) use ($id, $recipient) {
                    // Their replies may be forwarded as data for a while, whether or not Discord gives an ID below.
                    $this->state->markContacted($recipient);

                    // What they were waiting for in a relay may be this message: no more typing.
                    $this->relay?->stopTypingFor($recipient);

                    $messageId = is_object($message) ? (string) ($message->id ?? '') : '';

                    if (preg_match('~^[0-9]{15,22}\z~', $messageId) !== 1) {
                        // It went out, but Discord did not say which message it is: the console reports it as sent, unconfirmed, after its wait.
                        ($this->log)('warning', "Sent outbound DM {$id}, but Discord gave no message ID.", ['dm' => $id]);

                        return null;
                    }

                    // Before the acknowledgement: the console may be down for it, and the bot may stop meanwhile.
                    $this->state->markDmSent($id, $messageId);
                    ($this->log)('info', 'Sent an outbound DM', ['dm' => $id]);

                    return $this->acknowledge($id, $messageId);
                },
                function (Throwable $e) use ($id) {
                    // Never tried again: whether it reached the person is not known for certain, so the console is told it failed.
                    ($this->log)('warning', "Could not send outbound DM {$id}: " . $e->getMessage());

                    return $this->report($id, 'send_failed');
                },
            );
    }

    /**
     * @return PromiseInterface<null>
     */
    private function refuse(int $id, string $code, string $why): PromiseInterface
    {
        ($this->log)('warning', "Outbound DM {$id} {$why}: not sent.", ['dm' => $id]);

        return $this->report($id, $code);
    }

    /**
     * Tells the console the message was not sent, and why, by a fixed code.
     *
     * @return PromiseInterface<null>
     */
    private function report(int $id, string $code): PromiseInterface
    {
        return $this->client->post('/hmac/outdm/ack', ['id' => $id, 'error' => $code])
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->then(fn () => null);
    }

    /**
     * What went out and was not acknowledged yet, because the console was down: told again.
     *
     * @return PromiseInterface<null>
     */
    private function acknowledgeSent(): PromiseInterface
    {
        $chain = resolve(null);

        foreach ($this->state->dmsSent() as $id => $messageId) {
            $chain = $chain->then(fn () => $this->acknowledge($id, $messageId));
        }

        return $chain;
    }

    /**
     * @return PromiseInterface<null>
     */
    private function acknowledge(int $id, string $messageId): PromiseInterface
    {
        return $this->client->post('/hmac/outdm/ack', ['id' => $id, 'message_id' => $messageId])
            ->then(function (array $answer) use ($id) {
                // 400, 404 and 409: the console will not take it (it gave the row up as maybe sent): nothing more to tell.
                if (in_array($answer['status'], [200, 400, 404, 409], true)) {
                    $this->state->forgetDmSent($id);

                    return;
                }

                ($this->log)('warning', "Could not acknowledge outbound DM {$id}: HTTP status {$answer['status']}");
            })
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->then(fn () => null);
    }
}
