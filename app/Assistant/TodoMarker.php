<?php

declare(strict_types=1);

namespace App\Assistant;

/**
 * The line that ends an answer when the person asked for something to be done: "ADD TO-DO:" and the request.
 *
 * The chat's Claude has no tools. Like the hand-off to a lookup (see {@see HandOff}), it only writes a line, and the bot
 * decides what to do with it: whether the person may file requests, and whether it was filed already. The line is
 * never part of what the person is told.
 */
final class TodoMarker
{
    public const string MARKER = 'ADD TO-DO:';

    public const string REVIEW = '[review]';

    /** What is added to the request's confirmation when Sky reviews it first. */
    public const string REVIEWED = 'Sky reviews it first.';

    /**
     * Splits an answer into what it says and the request its last line files.
     *
     * Only the last line that has something on it counts, as with a hand-off: a line like it in the middle of an answer
     * is part of what it says. A line with the marker and no request files nothing and is not shown either.
     *
     * A request that changes numbers (the economy), changes what a feature covers or adds a whole new feature is marked
     * [review] right after the marker: Sky looks at it before anyone starts. Fixes and small tasks are not.
     *
     * @return array{string, string|null, bool} What to say, the request or null when there is none, and whether it
     *                                          needs Sky's review first.
     */
    public static function split(string $answer): array
    {
        $lines = preg_split('/\R/u', rtrim($answer)) ?: [''];
        $last = array_key_last($lines);

        if (! str_starts_with(ltrim($lines[$last]), self::MARKER)) {
            return [trim($answer), null, false];
        }

        $request = trim(substr(ltrim($lines[$last]), strlen(self::MARKER)));
        $review = stripos($request, self::REVIEW) === 0;
        array_pop($lines);

        if ($review) {
            $request = trim(substr($request, strlen(self::REVIEW)));
        }

        return [trim(implode("\n", $lines)), $request === '' ? null : $request, $review && $request !== ''];
    }

    /**
     * What makes two requests the same one: their words, whatever the case or the spaces.
     */
    public static function key(string $request): string
    {
        return sha1(mb_strtolower(preg_replace('/\s+/u', ' ', trim($request)) ?? $request));
    }
}
