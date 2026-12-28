<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use App\Console\Posting;
use App\Console\Settings;
use App\Console\State;
use App\Support\Download;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * Hands an allowlisted person's direct messages to the Assistant, through the bot console.
 *
 * The bot never talks to the Assistant itself: it gives the console the person's own words (text, or what a
 * voice message says, transcribed here), the console sends them on, and the bot polls it for what is to be posted.
 * A message the console takes gets no text of its own: the bot shows it is typing until the answer is there. Whatever
 * keeps a message from being sent or answered is told in a fixed text: never silence, and never "sent" for what was not.
 *
 * Only the author's own words are sent: the text of the message, or its voice note, and the pictures attached to it.
 * Embeds and forwards are never looked at. A picture is not downloaded here: the console is told where Discord
 * keeps it, and fetches it itself after checking it again. Only what the console would take is offered to it, and
 * the person is told, picture by picture, what was left out and why. The logs hold IDs, counts and lengths, never
 * what was said or answered, and never a link to a picture: it is signed.
 */
final class Relay
{
    /** What the console takes of a message. */
    private const int MAX_TEXT = 4000;

    /** An answer up to this long is posted whole. */
    private const int INLINE = 1800;

    /** A longer one is posted as about this much of its start, with the whole answer attached. */
    private const int LEAD = 600;

    /** The first characters of an answer that may be cut at a line break or a space, not before. */
    private const int LEAD_MINIMUM = 200;

    private const string ATTACHMENT = 'reply.txt';

    /** Pictures in one message. */
    private const int MAX_PICTURES = 8;

    /** A bigger picture is not sent. */
    private const int MAX_PICTURE_BYTES = 10 * 1024 * 1024;

    /** The only kinds of picture that are sent. */
    private const array PICTURE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** What the person is told when the console is older than the pictures. */
    private const string NO_PICTURES = 'The console does not take pictures yet.';

    private const string NOT_SENT = 'Nothing was sent to the Assistant.';

    private const string NOT_HEARD = "I couldn't hear anything in that voice message. " . self::NOT_SENT;

    private const string NOT_TRANSCRIBED = "I couldn't transcribe that voice message. " . self::NOT_SENT;

    private const string NO_TEXT = 'There was no text in that message. ' . self::NOT_SENT;

    private const string TOO_LONG = 'That is longer than 4000 characters. ' . self::NOT_SENT;

    private const string CAP = 'Too many relays for now, try again later. ' . self::NOT_SENT;

    private const string TOO_MANY_OPEN = 'The Assistant has earlier messages of yours open: wait for their answers. ' . self::NOT_SENT;

    private const string PAUSED = 'Paused by Sky. ' . self::NOT_SENT;

    private const string UNREACHABLE = 'The console is not reachable. ' . self::NOT_SENT;

    private const string REFUSED = 'The console refused that message. ' . self::NOT_SENT;

    private const string FAILED = 'The console failed on that message. ' . self::NOT_SENT;

    private const string EMPTY_ANSWER = 'The Assistant answered with nothing.';

    /** @var array<string, true> The messages already handled, by Discord ID: Discord can deliver one twice. */
    private array $seen = [];

    /** @var array<int, true> The relays whose answers are held back, by relay number, so that it is logged once. */
    private array $withheld = [];

    /** Seconds between typing indicators: Discord shows each one for about 10 seconds. */
    private const float TYPING_INTERVAL = 8.0;

    /**
     * Seconds after which the bot stops showing typing for a relay that got no answer, silently. It is longer than the
     * hour the console waits before it gives its notice, so that typing is shown until the person is told.
     */
    private const float TYPING_CAP = 3900.0;

    /**
     * @var array<string, array{author: string, every: TimerInterface, cap: TimerInterface}> The relays the bot shows
     *                                                                                      typing for, by Discord message ID.
     */
    private array $typing = [];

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
     * Whether this person's direct messages go to the Assistant.
     */
    public function wants(string $userId): bool
    {
        return $this->settings->relays($userId);
    }

    /**
     * What a message says after `chat:`, which keeps it in the bot's own chat, or null when it doesn't start with it.
     */
    public static function chatText(Message $message): ?string
    {
        return preg_match('/^\s*chat:\s*(\S.*)$/isu', (string) $message->content, $match) === 1 ? $match[1] : null;
    }

    /**
     * Sends a direct message to the Assistant. It never rejects.
     *
     * @return PromiseInterface<null>
     */
    public function handle(Message $message): PromiseInterface
    {
        $id = (string) $message->id;

        if (isset($this->seen[$id])) {
            return resolve(null);
        }

        $this->seen[$id] = true;
        $this->seen = array_slice($this->seen, -500, preserve_keys: true);

        $voice = VoiceMessage::isOne($message);
        // A voice message has an attachment of its own: it is audio, not a picture.
        [$pictures, $notes] = $voice ? [[], []] : self::pictures($message);

        if ($pictures !== [] || $notes !== []) {
            ($this->log)('info', 'Relayed pictures', ['user' => (string) $message->author->id, 'images' => count($pictures), 'rejected' => count($notes)]);
        }

        return $this->hear($message, $voice, $pictures !== [], $notes)
            ->then(fn (?string $text) => $text === null ? null : $this->submit($message, $text, $voice, $pictures, $notes));
    }

    /**
     * What a message's attachments come to: the pictures the console may be offered, and a sentence for each
     * attachment that is left out, with the reason.
     *
     * @return array{0: list<array{url: string, size: int, content_type: string}>, 1: list<string>}
     */
    private static function pictures(Message $message): array
    {
        $pictures = [];
        $notes = [];
        $number = 0;

        foreach ($message->attachments ?? [] as $attachment) {
            $number++;
            $type = strtolower((string) ($attachment->content_type ?? ''));
            $size = (int) ($attachment->size ?? 0);
            $url = (string) ($attachment->url ?? '');

            $reason = match (true) {
                $number > self::MAX_PICTURES => 'only ' . self::MAX_PICTURES . ' pictures go in one message.',
                ! in_array($type, self::PICTURE_TYPES, true) => 'it is not a PNG, JPEG, WebP or GIF.',
                $size < 1 => 'its size is not known.',
                $size > self::MAX_PICTURE_BYTES => 'it is bigger than 10 MB.',
                ! Download::allowed($url) => 'it does not come from Discord.',
                default => null,
            };

            if ($reason !== null) {
                $notes[] = "Image {$number} was not sent: {$reason}";

                continue;
            }

            // The place in the message, so that the console numbers its own notes the way this bot numbers theirs.
            $pictures[] = ['url' => $url, 'size' => $size, 'content_type' => $type, 'index' => $number];
        }

        return [$pictures, $notes];
    }

    /**
     * What the person said, or null when they were told why it isn't sent.
     *
     * @param bool $pictures Whether there are pictures to send, which are enough without words.
     * @param list<string> $notes What was left out of the pictures, and why.
     *
     * @return PromiseInterface<string|null>
     */
    private function hear(Message $message, bool $voice, bool $pictures, array $notes): PromiseInterface
    {
        if (! $voice) {
            $text = trim((string) $message->content);

            if ($text !== '' || $pictures) {
                return resolve($text);
            }

            return $this->reply($message, $notes === [] ? self::NO_TEXT : self::lines($notes) . self::NOT_SENT)->then(fn () => null);
        }

        return VoiceMessage::fromEnv()->transcribe($message)->then(
            function (string $text) use ($message) {
                ($this->log)('info', 'Transcribed a voice message for the relay', ['user' => (string) $message->author->id, 'characters' => mb_strlen($text)]);

                // Whisper makes up phrases for silence: they are not Sky's words.
                return NoSpeech::is($text) ? $this->reply($message, self::NOT_HEARD)->then(fn () => null) : $text;
            },
            fn (Throwable $e) => $this->reply($message, $e instanceof VoiceMessageTooLongException ? $e->getMessage() . ' ' . self::NOT_SENT : self::NOT_TRANSCRIBED)->then(fn () => null),
        );
    }

    /**
     * Each of the lines, ended by a line break.
     *
     * @param list<string> $lines
     */
    private static function lines(array $lines): string
    {
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * @param list<array{url: string, size: int, content_type: string}> $pictures
     * @param list<string> $notes What was left out of the pictures, and why: the first thing the person reads.
     *
     * @return PromiseInterface<null>
     */
    private function submit(Message $message, string $text, bool $voice, array $pictures = [], array $notes = []): PromiseInterface
    {
        // What a voice message said is shown in the DM, which shows no text for it.
        $quote = ($voice ? "> 🎤 {$text}\n" : '') . self::lines($notes);

        if (mb_strlen($text) > self::MAX_TEXT) {
            return $this->reply($message, $quote . self::TOO_LONG)->then(fn () => null);
        }

        $body = [
            'discord_message_id' => (string) $message->id,
            'author_id' => (string) $message->author->id,
            'text' => $text,
            'voice' => $voice,
        ];

        // Left out when there are none: that is what a console from before pictures takes.
        if ($pictures !== []) {
            $body['images'] = $pictures;
        }

        $failed = fn (Throwable $e) => $this->reply($message, $quote . ($e instanceof ConsoleUnreachableException ? self::UNREACHABLE : self::FAILED))->then(fn () => null);

        return $this->relay($body)->then(
            function (array $answer) use ($message, $quote, $body, $text, $failed) {
                // A console from before pictures refuses the field it does not know. The words are still sent.
                if (isset($body['images']) && $answer['status'] === 400 && str_starts_with((string) ($answer['body']['error'] ?? ''), 'unknown field')) {
                    if ($text === '') {
                        return $this->reply($message, $quote . self::NO_PICTURES . ' ' . self::NOT_SENT)->then(fn () => null);
                    }

                    unset($body['images']);

                    return $this->relay($body)->then(
                        fn (array $again) => $this->answered($message, $again, $quote . self::NO_PICTURES . " So only the text was sent.\n"),
                        $failed,
                    );
                }

                return $this->answered($message, $answer, $quote);
            },
            $failed,
        );
    }

    /**
     * Gives the console a message. The same message ID is the same relay: asking again after a timeout is safe.
     *
     * @param array<string, mixed> $body
     *
     * @return PromiseInterface<array{status: int, body: array<string, mixed>}>
     */
    private function relay(array $body): PromiseInterface
    {
        $send = fn () => $this->client->post('/hmac/relays', $body);

        return $send()->catch(fn (Throwable $e) => $e instanceof ConsoleUnreachableException ? $send() : throw $e);
    }

    /**
     * @param array{status: int, body: array<string, mixed>} $answer
     *
     * @return PromiseInterface<null>
     */
    private function answered(Message $message, array $answer, string $quote): PromiseInterface
    {
        $code = $answer['body']['code'] ?? null;

        if ($answer['status'] === 200) {
            // The console had it already: it was dealt with then.
            if (($answer['body']['duplicate'] ?? false) === true) {
                return resolve(null);
            }

            // Only what the person can't see for themselves is said: what was heard, and what was left out.
            $said = rtrim($quote);

            return ($said === '' ? resolve(true) : $this->reply($message, $said))->then(function () use ($message) {
                // The answer takes minutes: the DM shows the bot is typing until it is posted.
                $this->startTyping($message);

                return null;
            });
        }

        // The console decides who may relay, and whether the relay is on: for anyone else this is an ordinary chat.
        if ($answer['status'] === 403 && ($code === 'not_allowed' || $code === 'relay_off')) {
            DirectChat::receive($message, $this->discord);

            return resolve(null);
        }

        $text = match (true) {
            $answer['status'] === 429 && $code === 'too_many_open' => self::TOO_MANY_OPEN,
            $answer['status'] === 429 => self::CAP,
            $answer['status'] === 503 && $code === 'paused' => self::PAUSED,
            $answer['status'] === 400 => self::REFUSED,
            default => self::FAILED,
        };

        return $this->reply($message, $quote . $text)->then(fn () => null);
    }

    /**
     * Answers a message of the person's, as a reply to it.
     *
     * @return PromiseInterface<bool> Whether it was sent. It never rejects.
     */
    private function reply(Message $message, string $content): PromiseInterface
    {
        return $message->channel->sendMessage(Posting::builder($this->discord, $content, (string) $message->channel_id, (string) $message->id))
            ->then(fn () => true)
            ->catch(function (Throwable $e) {
                ($this->log)('warning', 'Could not send a DM: ' . $e->getMessage());

                return false;
            });
    }

    /**
     * Posts what the console has ready: the Assistant's answers, and the fixed notices of relays that got nowhere.
     * One poll at a time; it never rejects.
     *
     * @return PromiseInterface<null>
     */
    public function deliver(): PromiseInterface
    {
        if ($this->polling) {
            return resolve(null);
        }

        $this->polling = true;

        return $this->client->get('/hmac/relays?pending=1')
            ->then(function (array $answer) {
                if ($answer['status'] !== 200) {
                    ($this->log)('warning', "Could not list the relays to post: HTTP status {$answer['status']}");

                    return null;
                }

                // One after the other, so that answers come in the order they were asked.
                $chain = resolve(null);

                foreach ((array) ($answer['body']['relays'] ?? []) as $row) {
                    if (is_array($row)) {
                        $chain = $chain->then(fn () => $this->post($row));
                    }
                }

                return $chain;
            })
            // An unreachable console is logged once by the client, when it goes down.
            ->catch(fn (ConsoleUnreachableException $e) => null)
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
        $messageId = $row['discord_message_id'] ?? null;
        $authorId = $row['author_id'] ?? null;

        if (! is_int($id) || ! is_string($messageId) || ! is_string($authorId)) {
            ($this->log)('warning', 'The console listed a relay that cannot be posted.');

            return resolve(null);
        }

        // Whoever asked may have been removed from the allowlist or demoted since: nothing of theirs is posted then, and
        // it is not acknowledged either, so that the console still has it. This holds for the notices as well.
        if (! $this->settings->mayReceive($authorId)) {
            $this->stopTyping($messageId, 'withheld');

            if (! isset($this->withheld[$id])) {
                $this->withheld[$id] = true;
                $this->withheld = array_slice($this->withheld, -500, preserve_keys: true);
                ($this->log)('warning', "Held back relay {$id}: its author is not allowed to relay.", ['relay' => $id]);
            }

            return resolve(null);
        }

        // Posted before, and only the acknowledgement was lost: never post it again.
        if ($this->state->posted($id)) {
            $this->stopTyping($messageId, 'answered');

            return $this->acknowledge($id);
        }

        $content = match ($row['state'] ?? null) {
            'answered' => is_string($row['reply'] ?? null) && trim($row['reply']) !== '' ? $row['reply'] : self::EMPTY_ANSWER,
            'timeout', 'failed' => is_string($row['notice'] ?? null) && $row['notice'] !== '' ? $row['notice'] : self::FAILED,
            default => null,
        };

        if ($content === null) {
            return resolve(null);
        }

        // What the console left out of the pictures comes first, as it would have if it had been known at once.
        $content = self::lines(self::notes($row['image_notes'] ?? null)) . $content;

        return Posting::dm($this->discord, $authorId)
            ->then(fn ($channel) => $channel->sendMessage(self::answer($this->discord, $content, (string) $channel->id, $messageId)))
            ->then(
                function () use ($id, $messageId) {
                    // Before the acknowledgement: the console may be down for it, and the bot may stop meanwhile.
                    $this->state->markPosted($id);
                    $this->stopTyping($messageId, 'answered');
                    ($this->log)('info', 'Posted a relay answer', ['relay' => $id]);

                    return $this->acknowledge($id);
                },
                function (Throwable $e) use ($id) {
                    // Left as it is: the next poll lists it again.
                    ($this->log)('warning', "Could not post relay {$id}: " . $e->getMessage());
                },
            );
    }

    /**
     * Shows typing in the person's DM, now and every few seconds, until the relay's answer is posted, an outbound DM
     * reaches them, or the cap passes. Nothing is said when the cap does.
     */
    private function startTyping(Message $message): void
    {
        $messageId = (string) $message->id;
        $author = (string) $message->author->id;
        $channel = $message->channel;

        // Once per message: handle() drops a message it saw before.
        $loop = $this->discord->getLoop();
        $this->showTyping($channel);
        $this->typing[$messageId] = [
            'author' => $author,
            'every' => $loop->addPeriodicTimer(self::TYPING_INTERVAL, fn () => $this->showTyping($channel)),
            'cap' => $loop->addTimer(self::TYPING_CAP, fn () => $this->stopTyping($messageId, 'cap')),
        ];
        ($this->log)('info', 'Showing typing for a relay', ['user' => $author]);
    }

    private function showTyping(Channel $channel): void
    {
        $channel->broadcastTyping()->catch(function (Throwable $e) {
            ($this->log)('debug', 'Could not show typing in a DM: ' . $e->getMessage());
        });
    }

    /**
     * Stops showing typing for a relay.
     *
     * @param string $reason Why: answered, outbound, withheld or cap.
     */
    private function stopTyping(string $messageId, string $reason): void
    {
        $typing = $this->typing[$messageId] ?? null;

        if ($typing === null) {
            return;
        }

        unset($this->typing[$messageId]);
        $loop = $this->discord->getLoop();
        $loop->cancelTimer($typing['every']);
        $loop->cancelTimer($typing['cap']);
        ($this->log)('info', 'Stopped showing typing for a relay', ['user' => $typing['author'], 'reason' => $reason]);
    }

    /**
     * The Assistant has sent this person a DM of its own: whatever they were waiting for is there.
     */
    public function stopTypingFor(string $userId): void
    {
        foreach ($this->typing as $messageId => $typing) {
            if ($typing['author'] === $userId) {
                $this->stopTyping((string) $messageId, 'outbound');
            }
        }
    }

    /**
     * The sentences the console says about the pictures it left out. It is a list of texts, and nothing else is trusted.
     *
     * @return list<string>
     */
    private static function notes(mixed $notes): array
    {
        if (! is_array($notes)) {
            return [];
        }

        $texts = array_values(array_filter($notes, fn (mixed $note) => is_string($note) && $note !== ''));

        return array_map(fn (string $note) => mb_substr($note, 0, 200), array_slice($texts, 0, self::MAX_PICTURES));
    }

    /**
     * @return PromiseInterface<null>
     */
    private function acknowledge(int $id): PromiseInterface
    {
        return $this->client->post('/hmac/relays/ack', ['id' => $id])
            ->then(function (array $answer) use ($id) {
                if ($answer['status'] === 200 || $answer['status'] === 404) {
                    $this->state->forgetPosted($id);

                    return;
                }

                ($this->log)('warning', "Could not acknowledge relay {$id}: HTTP status {$answer['status']}");
            })
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->then(fn () => null);
    }

    /**
     * The post for an answer: whole when it is short, otherwise its start and the whole answer attached.
     */
    public static function answer(Discord $discord, string $text, string $channelId, string $replyTo): MessageBuilder
    {
        if (mb_strlen($text) <= self::INLINE) {
            return Posting::builder($discord, $text, $channelId, $replyTo);
        }

        return Posting::builder($discord, self::lead($text) . "\n… (the whole answer is in " . self::ATTACHMENT . ')', $channelId, $replyTo)
            ->addFileFromContent(self::ATTACHMENT, $text);
    }

    /**
     * About the first {@see LEAD} characters of a text, cut at a line break, never inside a link or a code block.
     */
    public static function lead(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [$text];
        $lead = [];
        $length = 0;

        foreach ($lines as $line) {
            if ($length + mb_strlen($line) > self::LEAD) {
                break;
            }

            $lead[] = $line;
            $length += mb_strlen($line) + 1;
        }

        // A code block that is cut stays out whole.
        $fences = array_keys(array_filter($lead, fn (string $line) => preg_match('/^\s*```/u', $line) === 1));

        if (count($fences) % 2 === 1) {
            $lead = array_slice($lead, 0, end($fences));
        }

        $lead = rtrim(implode("\n", $lead));

        if (mb_strlen($lead) >= self::LEAD_MINIMUM) {
            return $lead;
        }

        // The first line is long: cut it at a space, and never inside a link.
        $cut = mb_substr($text, 0, self::LEAD);
        $space = mb_strrpos($cut, ' ');
        $cut = $space !== false && $space >= self::LEAD_MINIMUM ? mb_substr($cut, 0, $space) : preg_replace('/\S*:\/\/\S*$/u', '', $cut);

        // Not inside a code block either.
        if (substr_count($cut, '```') % 2 === 1) {
            $cut = mb_substr($cut, 0, mb_strrpos($cut, '```'));
        }

        // A link glued to the text before it leaves nothing: the plain cut is better than no start at all.
        return rtrim($cut) !== '' ? rtrim($cut) : rtrim(mb_substr($text, 0, self::LEAD));
    }
}
