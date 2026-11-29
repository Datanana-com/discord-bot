<?php

declare(strict_types=1);

namespace App\Console;

use Closure;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;

use function React\Promise\reject;

/**
 * Talks to the bot console's signed routes (`/hmac/*`), without ever blocking the event loop.
 *
 * Every call carries the key's id, the time and an HMAC of the method, the exact request target, the time and
 * the body. The key is read from its file when first needed, and is never printed, logged or sent anywhere.
 *
 * A call resolves with the console's answer, whatever its status: what a status means is for the caller, which
 * switches on the answer's `code`, never on its `error` text. A console that can't be reached, or answers
 * too slowly, rejects with a {@see ConsoleUnreachableException}.
 */
final class Client
{
    /** Seconds before a call is given up. */
    private const float TIMEOUT = 3.0;

    /** The key's id, as the console knows it. */
    private const string KEY_ID = 'bot';

    private ?string $key = null;

    /** Whether the missing key was already warned about. */
    private bool $warned = false;

    /** Whether the console was last found unreachable, to log it when that changes and not at every poll. */
    private bool $down = false;

    /**
     * @param string $url The console's address, or empty when there is none.
     * @param string $keyFile The file that holds the key.
     * @param Closure(string, string): void $log Logs a message at a level.
     */
    public function __construct(private readonly string $url, private readonly string $keyFile, private readonly Closure $log)
    {
    }

    /**
     * @param Closure(string, string): void $log
     */
    public static function fromEnv(Closure $log): self
    {
        return new self(rtrim((string) env('BOT_CONSOLE_URL', ''), '/'), (string) env('BOT_CONSOLE_KEY_FILE', ''), $log);
    }

    /**
     * Whether there is a console to talk to: its address is set and its key can be read.
     */
    public function configured(): bool
    {
        // Silent: the DM events say once that the key is missing, and whoever has no console has no link.
        return $this->url !== '' && $this->key(false) !== null;
    }

    /**
     * @param string $target The path and query, exactly as sent and signed.
     *
     * @return PromiseInterface<array{status: int, body: array<string, mixed>}>
     */
    public function get(string $target): PromiseInterface
    {
        return $this->call('GET', $target, '');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return PromiseInterface<array{status: int, body: array<string, mixed>}>
     */
    public function post(string $target, array $body): PromiseInterface
    {
        try {
            return $this->call('POST', $target, json_encode($body, JSON_THROW_ON_ERROR));
        } catch (JsonException $e) {
            return reject(new RuntimeException('The request could not be encoded.', previous: $e));
        }
    }

    /**
     * @return PromiseInterface<array{status: int, body: array<string, mixed>}>
     */
    private function call(string $method, string $target, string $body): PromiseInterface
    {
        $key = $this->url === '' ? null : $this->key();

        if ($key === null) {
            return reject(new ConsoleUnreachableException('The console is not set up.'));
        }

        $ts = (string) time();
        $headers = [
            'x-key-id' => self::KEY_ID,
            'x-ts' => $ts,
            'x-sig' => hash_hmac('sha256', implode("\n", [$method, $target, $ts, hash('sha256', $body)]), $key),
        ];

        if ($method === 'POST') {
            $headers['content-type'] = 'application/json';
        }

        try {
            $browser = (new Browser())->withFollowRedirects(false)->withRejectErrorResponse(false)->withTimeout(self::TIMEOUT);
            $request = $method === 'POST'
                ? $browser->post($this->url . $target, $headers, $body)
                : $browser->get($this->url . $target, $headers);
        } catch (Throwable $e) {
            return reject(new ConsoleUnreachableException('The console could not be called.', previous: $e));
        }

        return $request->then(
            function (ResponseInterface $response) {
                if ($this->down) {
                    $this->down = false;
                    ($this->log)('info', 'The console is reachable again.');
                }

                return ['status' => $response->getStatusCode(), 'body' => self::decode((string) $response->getBody())];
            },
            function (Throwable $e) {
                if (! $this->down) {
                    $this->down = true;
                    ($this->log)('warning', 'The console is not reachable.');
                }

                throw new ConsoleUnreachableException('The console could not be reached.', previous: $e);
            },
        );
    }

    /**
     * @return array<string, mixed> An empty list for what is not a JSON object, as a 304 has no body.
     */
    private static function decode(string $body): array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The key, read when first needed. Without one nothing is sent, and the log says so once.
     */
    private function key(bool $warn = true): ?string
    {
        if ($this->key !== null) {
            return $this->key;
        }

        $key = $this->keyFile === '' ? false : @file_get_contents($this->keyFile);
        $key = $key === false ? '' : trim($key);

        if ($key === '') {
            if ($warn && ! $this->warned) {
                $this->warned = true;
                ($this->log)('warning', 'The console key file is missing, unreadable or empty.');
            }

            return null;
        }

        return $this->key = $key;
    }
}
