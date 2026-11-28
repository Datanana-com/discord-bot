<?php

declare(strict_types=1);

namespace App\Console;

use Closure;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use RuntimeException;
use Throwable;

/**
 * Tells the bot console that a private message was handled, so that DMs show in its history.
 *
 * What it sends is metadata only: ids, lengths, an outcome and a fixed reason. Never what was said or answered.
 * It is best effort: a console that is down, slow or unset never affects answering, and nothing waits for it.
 */
final class DmEvents
{
    /** Seconds before a report is given up. */
    private const float TIMEOUT = 3.0;

    private const string PATH = '/hmac/dm-events';

    /** The key's id, as the console knows it. */
    private const string KEY_ID = 'bot';

    /** Whether the missing key was already warned about. */
    private bool $warned = false;

    private ?string $key = null;

    /**
     * @param string $url The console's address, or empty to report nothing.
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
     * Reports one DM. Returns at once, whatever becomes of the report.
     *
     * @param array<string, mixed> $event
     */
    public function report(array $event): void
    {
        if ($this->url === '') {
            return;
        }

        $key = $this->key();

        if ($key === null) {
            return;
        }

        try {
            $body = json_encode($event, JSON_THROW_ON_ERROR);
            $ts = (string) time();
            $signature = hash_hmac('sha256', implode("\n", ['POST', self::PATH, $ts, hash('sha256', $body)]), $key);

            (new Browser())
                ->withFollowRedirects(false)
                ->withRejectErrorResponse(false)
                ->withTimeout(self::TIMEOUT)
                ->post($this->url . self::PATH, [
                    'content-type' => 'application/json',
                    'x-key-id' => self::KEY_ID,
                    'x-ts' => $ts,
                    'x-sig' => $signature,
                ], $body)
                ->then(function (ResponseInterface $response) {
                    if ($response->getStatusCode() < 200 || $response->getStatusCode() > 299) {
                        throw new RuntimeException("HTTP status {$response->getStatusCode()}");
                    }
                })
                ->catch($this->failed(...));
        } catch (Throwable $e) {
            // Whatever is wrong with the address, answering goes on.
            $this->failed($e);
        }
    }

    private function failed(Throwable $e): void
    {
        ($this->log)('warning', 'Could not report a DM to the console: ' . $e->getMessage());
    }

    /**
     * The key, read when first needed. Without one nothing is reported, and the log says so once.
     */
    private function key(): ?string
    {
        if ($this->key !== null) {
            return $this->key;
        }

        $key = $this->keyFile === '' ? false : @file_get_contents($this->keyFile);
        $key = $key === false ? '' : trim($key);

        if ($key === '') {
            if (! $this->warned) {
                $this->warned = true;
                ($this->log)('warning', 'Could not report a DM to the console: the key file is missing, unreadable or empty.');
            }

            return null;
        }

        return $this->key = $key;
    }
}
