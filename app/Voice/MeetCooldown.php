<?php

declare(strict_types=1);

namespace App\Voice;

use Closure;

/**
 * How often one person may start a /meet: once every 10 minutes in a server. A meeting pings the people invited,
 * so without it one member could spam them.
 *
 * Kept in memory, per server and person: a restart forgets it, which only lets one more meeting through.
 */
final class MeetCooldown
{
    /** How many seconds must pass between two meetings of the same person. */
    public const int SECONDS = 600;

    /** @var array<string, float> When each person last started one, by server and person. */
    private static array $started = [];

    /** @var (Closure(): float)|null What tells the time, when a test says so. */
    private static ?Closure $clock = null;

    /**
     * Counts a meeting for the person, unless they started one too recently.
     *
     * @return int How many seconds they must wait: 0 when the meeting may start, and was counted.
     */
    public static function take(string $guildId, string $userId): int
    {
        $now = self::now();

        // Whoever waited long enough is forgotten, so the list never outgrows the people who met in the last 10 minutes.
        self::$started = array_filter(self::$started, fn (float $at) => $now - $at < self::SECONDS);

        $key = "{$guildId}:{$userId}";

        if (isset(self::$started[$key])) {
            return max(1, (int) ceil(self::SECONDS - ($now - self::$started[$key])));
        }

        self::$started[$key] = $now;

        return 0;
    }

    /**
     * Gives a meeting back, when it could not start: the person has not met.
     */
    public static function release(string $guildId, string $userId): void
    {
        unset(self::$started["{$guildId}:{$userId}"]);
    }

    /**
     * Forgets every meeting, and what tells the time: for tests.
     *
     * @param (Closure(): float)|null $clock What tells the time instead of the machine, in seconds.
     */
    public static function reset(?Closure $clock = null): void
    {
        self::$started = [];
        self::$clock = $clock;
    }

    private static function now(): float
    {
        // hrtime doesn't step when the machine's clock does.
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }
}
