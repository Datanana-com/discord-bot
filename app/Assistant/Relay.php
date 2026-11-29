<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use App\Console\Posting;
use App\Console\Settings;
use App\Console\State;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * Hands an allowlisted person's direct messages to the Assistant, through the bot console.
 *
 * The bot never talks to the Assistant itself: it gives the console the person's own words (text, or what a
 * voice message says, transcribed here), the console sends them on, and the bot polls it for what is to be posted.
 * Whatever happens, the person is told in a fixed text: never silence, and never "sent" for what was not.
 *
 * Only the author's own words are sent: the text of the message, or its voice note. Embeds, forwards and other
 * attachments are never looked at. The logs hold IDs, counts and lengths, never what was said or answered.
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

    private const string ACK = '→ Assistant. The console has it. I will post the answer here.';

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

        return $this->hear($message, $voice)
            ->then(fn (?string $text) => $text === null ? null : $this->submit($message, $text, $voice));
    }

    /**
     * What the person said, or null when they were told why it isn't sent.
     *
     * @return PromiseInterface<string|null>
     */
    private function hear(Message $message, bool $voice): PromiseInterface
    {
        if (! $voice) {
            $text = trim((string) $message->content);

            return $text === '' ? $this->reply($message, self::NO_TEXT)->then(fn () => null) : resolve($text);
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
     * @return PromiseInterface<null>
     */
    private function submit(Message $message, string $text, bool $voice): PromiseInterface
    {
        // What a voice message said is shown in the DM, which shows no text for it.
        $quote = $voice ? "> 🎤 {$text}\n" : '';

        if (mb_strlen($text) > self::MAX_TEXT) {
            return $this->reply($message, $quote . self::TOO_LONG)->then(fn () => null);
        }

        $body = [
            'discord_message_id' => (string) $message->id,
            'author_id' => (string) $message->author->id,
            'text' => $text,
            'voice' => $voice,
        ];
        // The same message ID is the same relay: asking again after a timeout is safe.
        $send = fn () => $this->client->post('/hmac/relays', $body);

        return $send()
            ->catch(fn (Throwable $e) => $e instanceof ConsoleUnreachableException ? $send() : throw $e)
            ->then(
                fn (array $answer) => $this->answered($message, $answer, $quote),
                fn (Throwable $e) => $this->reply($message, $quote . ($e instanceof ConsoleUnreachableException ? self::UNREACHABLE : self::FAILED))->then(fn () => null),
            );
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
            // The console had it already: the person was told then.
            return ($answer['body']['duplicate'] ?? false) === true
                ? resolve(null)
                : $this->reply($message, $quote . self::ACK)->then(fn () => null);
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
            if (! isset($this->withheld[$id])) {
                $this->withheld[$id] = true;
                $this->withheld = array_slice($this->withheld, -500, preserve_keys: true);
                ($this->log)('warning', "Held back relay {$id}: its author is not allowed to relay.", ['relay' => $id]);
            }

            return resolve(null);
        }

        // Posted before, and only the acknowledgement was lost: never post it again.
        if ($this->state->posted($id)) {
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

        return Posting::dm($this->discord, $authorId)
            ->then(fn ($channel) => $channel->sendMessage(self::answer($this->discord, $content, (string) $channel->id, $messageId)))
            ->then(
                function () use ($id) {
                    // Before the acknowledgement: the console may be down for it, and the bot may stop meanwhile.
                    $this->state->markPosted($id);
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
