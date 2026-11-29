<?php

declare(strict_types=1);

namespace App\Assistant;

/**
 * How much of the bot's time and subscription direct messages may use: per person, per day, and all
 * chats together.
 *
 * Every message is an answer from Claude and a voice message is also a download, a conversion and a
 * transcription, so the limits are on what the bot takes on, not on what it answers: a message over a
 * limit is refused with a fixed text, and costs nothing else. The defaults are well above what a person
 * chatting uses, and each can be changed in the environment (see docs/configuration.md).
 */
final class DirectLimits
{
    /** Messages one person may send in {@see WINDOW} seconds, unless DM_MESSAGES_PER_MINUTE says otherwise. */
    public const int PER_WINDOW = 12;

    /** Messages one person may send in a day, unless DM_MESSAGES_PER_DAY says otherwise. */
    public const int PER_DAY = 400;

    /** Voice messages one person may send in a day, unless DM_VOICE_MESSAGES_PER_DAY says otherwise. */
    public const int VOICE_PER_DAY = 60;

    /** Messages being answered at once in all chats together, unless DM_AT_ONCE says otherwise. */
    public const int AT_ONCE = 16;

    /** Messages of one person that are waiting or being answered at once: their chat answers one at a time, so more would only fill the room of everyone else. */
    public const int PER_PERSON = 3;

    /** Seconds a person's rate is counted over. */
    public const int WINDOW = 60;

    /** Seconds in a day, counted from a person's first message of that day. */
    private const int DAY = 86400;

    /** What the person is told when a limit is reached. */
    public const string REFUSED = "I can't take more messages from you for now. Please try again in a while.";

    /** @var array<string, list<float>> The times of each person's messages in the last window, by user ID. */
    private static array $recent = [];

    /** @var array<string, array{float, int, int}> When each person's day started, how many messages and voice messages they sent in it. */
    private static array $days = [];

    /** @var array<string, float> When each person was last told a limit was reached: they are told once per window. */
    private static array $told = [];

    /** How many messages are waiting or being answered, in all chats. */
    private static int $inFlight = 0;

    /** @var array<string, int> How many of them are each person's, by user ID. */
    private static array $mine = [];

    /** Seconds {@see now()} is ahead of the clock. Only tests move it, to get past a window or a day without waiting. */
    private static float $ahead = 0.0;

    /**
     * The time the limits count in, in seconds.
     */
    public static function now(): float
    {
        return microtime(true) + self::$ahead;
    }

    /**
     * Moves {@see now()} forward. For tests.
     */
    public static function advance(float $seconds): void
    {
        self::$ahead += $seconds;
    }

    /**
     * Counts a message, unless a limit is reached.
     *
     * @param float $now The time of the message, in seconds.
     *
     * @return string|null Which limit was reached ('rate', 'day', 'voice-day', 'busy' or 'busy-self'), or null when the message may be answered.
     */
    public static function admit(string $userId, bool $voice, float $now): ?string
    {
        if ((self::$mine[$userId] ?? 0) >= self::PER_PERSON) {
            return 'busy-self';
        }

        if (self::$inFlight >= self::limit('DM_AT_ONCE', self::AT_ONCE)) {
            return 'busy';
        }

        $recent = array_values(array_filter(self::$recent[$userId] ?? [], fn (float $at) => $now - $at < self::WINDOW));

        if (count($recent) >= self::limit('DM_MESSAGES_PER_MINUTE', self::PER_WINDOW)) {
            self::$recent[$userId] = $recent;

            return 'rate';
        }

        [$start, $messages, $voices] = self::$days[$userId] ?? [$now, 0, 0];

        if ($now - $start >= self::DAY) {
            [$start, $messages, $voices] = [$now, 0, 0];
        }

        if ($messages >= self::limit('DM_MESSAGES_PER_DAY', self::PER_DAY)) {
            return 'day';
        }

        if ($voice && $voices >= self::limit('DM_VOICE_MESSAGES_PER_DAY', self::VOICE_PER_DAY)) {
            return 'voice-day';
        }

        $recent[] = $now;
        self::$recent[$userId] = $recent;
        self::$days[$userId] = [$start, $messages + 1, $voices + ($voice ? 1 : 0)];
        self::$inFlight++;
        self::$mine[$userId] = (self::$mine[$userId] ?? 0) + 1;

        return null;
    }

    /**
     * A message that was admitted has been answered, or given up.
     */
    public static function done(string $userId): void
    {
        self::$inFlight = max(0, self::$inFlight - 1);
        self::$mine[$userId] = max(0, (self::$mine[$userId] ?? 0) - 1);

        if (self::$mine[$userId] === 0) {
            unset(self::$mine[$userId]);
        }
    }

    /**
     * Whether the person should be told that a limit was reached: once per window, so that
     * telling them is not what a flood of messages gets.
     */
    public static function mayTell(string $userId, float $now): bool
    {
        if ($now - (self::$told[$userId] ?? -self::WINDOW) < self::WINDOW) {
            return false;
        }

        self::$told[$userId] = $now;

        return true;
    }

    /**
     * Drops what is known of people whose messages no longer count, so that the numbers stay small.
     */
    public static function forgetIdle(float $now): void
    {
        foreach (self::$recent as $userId => $times) {
            if ($times === [] || $now - max($times) >= self::WINDOW) {
                unset(self::$recent[$userId]);
            }
        }

        foreach (self::$days as $userId => [$start]) {
            if ($now - $start >= self::DAY) {
                unset(self::$days[$userId]);
            }
        }

        foreach (self::$told as $userId => $at) {
            if ($now - $at >= self::WINDOW) {
                unset(self::$told[$userId]);
            }
        }
    }

    /**
     * Forgets everything counted. For tests.
     */
    public static function reset(): void
    {
        self::$recent = [];
        self::$days = [];
        self::$told = [];
        self::$inFlight = 0;
        self::$mine = [];
        self::$ahead = 0.0;
    }

    /**
     * A limit from the environment: a whole number of 1 or more, else the default.
     */
    private static function limit(string $name, int $default): int
    {
        return filter_var(env($name, $default), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: $default;
    }
}
