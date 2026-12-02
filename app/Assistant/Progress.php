<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Console\Client;
use App\Console\ConsoleUnreachableException;
use App\Console\Settings;
use Closure;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * What a collaborator's DM chat may be told about how far a feature is from going live.
 *
 * Only for someone the console lists with the scope `progress`, and only what the console answers for them: the
 * bot reads no tracker, repository or file itself. The console's answer is not trusted either. Whatever Claude is
 * given, the person can ask it to repeat, so the bot copies only the known fields, with their types and lengths,
 * and drops a whole feature that holds a link, a long number, a handle, code or a word for private or unreleased
 * material (the same default-deny the console applies to its own registry). Anything wrong, or no console,
 * is no block: the chat answers as it did before.
 *
 * Logs hold counts only, never the text.
 */
final class Progress
{
    /** What the console may call a feature's status, and how Claude is told. */
    private const array STATUSES = [
        'planned' => 'planned',
        'in-progress' => 'in progress',
        'testing' => 'in testing, not released to players',
        'ready' => 'ready, waiting for the go-live',
        'live' => 'live',
    ];

    private const int MAX_FEATURES = 10;

    private const int MAX_ITEMS = 8;

    private const int MAX_ALIASES = 6;

    private const int NAME = 60;

    private const int ALIAS = 40;

    private const int SUMMARY = 240;

    private const int ITEM = 140;

    /**
     * What must not reach a collaborator: links, long numbers (prices, amounts, hashes, ticket numbers), handles,
     * code and control characters, and words that mark private or unreleased material.
     */
    private const array DENIED = [
        '~https?:|www\.|\.com\b|\.pt\b|\.io\b~i',
        '~[0-9]{3,}~',
        '~[0-9a-f]{7,}~i',
        '~[@`<>{}\[\]\\\\|\x00-\x1f]~',
        '~\b(poke|decision|flag|token|secret|password|credential|webhook|api[- ]?key|key|e-?redes|edp|sky|gold|calorie|price|cost|odds|drop[- ]?rate|euro|usd)s?\b~i',
        '~[€$£%]~u',
        '~\b(pr|issue)\s*#?\d~i',
        '~#\d~',
    ];

    /**
     * @param Closure(string, string, array<string, mixed>=): void $log
     */
    public function __construct(
        private readonly Client $client,
        private readonly Settings $settings,
        private readonly Closure $log,
    ) {
    }

    /**
     * The block for this person's prompt, or an empty string when they may not read progress or there is none.
     * Asked again once the console has answered: a scope taken away meanwhile means nothing is given.
     *
     * @return PromiseInterface<string> It never rejects.
     */
    public function for(string $userId): PromiseInterface
    {
        if (! $this->settings->progress($userId)) {
            return resolve('');
        }

        return $this->client->get('/hmac/progress?author=' . rawurlencode($userId))
            ->then(function (array $answer) use ($userId) {
                if ($answer['status'] !== 200) {
                    ($this->log)('info', 'Progress not given to a DM', ['user' => $userId, 'status' => $answer['status']]);

                    return '';
                }

                // The console answered for the person as they were when asked: they may be gone from the list since.
                if (! $this->settings->progress($userId)) {
                    ($this->log)('info', 'Progress dropped: the scope was taken away', ['user' => $userId]);

                    return '';
                }

                $block = self::format($answer['body']);

                if ($block === '') {
                    ($this->log)('info', 'Progress not given to a DM', ['user' => $userId, 'status' => $answer['status']]);

                    return '';
                }

                ($this->log)('info', 'Gave progress to a DM', ['user' => $userId, 'characters' => mb_strlen($block)]);

                return $block;
            })
            ->catch(function (Throwable $e) use ($userId) {
                if (! $e instanceof ConsoleUnreachableException) {
                    ($this->log)('warning', 'Could not get progress: ' . $e::class, ['user' => $userId]);
                }

                return '';
            });
    }

    /**
     * What the prompt says of the console's answer: only known fields that pass, nothing else.
     *
     * @param array<string, mixed> $body
     */
    public static function format(array $body): string
    {
        $features = [];

        foreach (array_slice(is_array($body['features'] ?? null) ? array_values($body['features']) : [], 0, self::MAX_FEATURES) as $raw) {
            $feature = self::feature($raw);

            if ($feature !== null) {
                $features[] = $feature;
            }
        }

        if ($features === []) {
            return '';
        }

        return "Project progress you may share (read-only notes on how far features are from going live, from the project's tracker):\n\n" . implode("\n\n", $features);
    }

    private static function feature(mixed $f): ?string
    {
        if (! is_array($f) || ! is_string($f['status'] ?? null) || ! isset(self::STATUSES[$f['status']]) || ! preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) ($f['updated'] ?? ''))) {
            return null;
        }

        $aliases = $f['aliases'] ?? [];
        $done = $f['done'] ?? [];
        $remaining = $f['remaining'] ?? [];

        if (! self::text($f['name'] ?? null, self::NAME) || ! self::text($f['summary'] ?? null, self::SUMMARY)
            || ! self::texts($aliases, self::ALIAS, self::MAX_ALIASES) || ! self::texts($done, self::ITEM, self::MAX_ITEMS) || ! self::texts($remaining, self::ITEM, self::MAX_ITEMS)) {
            return null;
        }

        $stale = ($f['stale'] ?? false) === true ? ', may be out of date' : '';
        $lines = [
            "## {$f['name']}" . ($aliases === [] ? '' : ' (also called: ' . implode(', ', $aliases) . ')'),
            'Status: ' . self::STATUSES[$f['status']] . " (updated {$f['updated']}{$stale})",
            $f['summary'],
            'Done:' . ($done === [] ? ' nothing listed' : ''),
            ...array_map(fn (string $item) => "- {$item}", $done),
            'Still to do before it goes live:' . ($remaining === [] ? ' nothing listed' : ''),
            ...array_map(fn (string $item) => "- {$item}", $remaining),
        ];

        return implode("\n", $lines);
    }

    private static function text(mixed $value, int $max): bool
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            return false;
        }

        foreach (self::DENIED as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return false;
            }
        }

        return true;
    }

    private static function texts(mixed $values, int $max, int $count): bool
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > $count) {
            return false;
        }

        foreach ($values as $value) {
            if (! self::text($value, $max)) {
                return false;
            }
        }

        return true;
    }
}
