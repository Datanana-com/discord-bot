<?php

declare(strict_types=1);

namespace App\Voice;

use RuntimeException;

/**
 * Who was in a call, kept next to its transcript as participants.txt: one user ID a line, nothing else.
 *
 * /recall only answers from a call to someone who was in it. A call from before this file existed has none,
 * and stays open to everyone in the server, as it was when it was recorded.
 */
final class Participants
{
    public const string FILE = 'participants.txt';

    /**
     * Starts a call's list, with whoever is in the channel already. The file exists from then on, which is what
     * tells a call that keeps a list from one that doesn't.
     *
     * @param list<string> $userIds
     *
     * @throws RuntimeException When the list can't be written.
     */
    public static function start(string $directory, array $userIds): void
    {
        $ids = array_values(array_unique(array_map('strval', $userIds)));

        self::write($directory, $ids === [] ? '' : implode("\n", $ids) . "\n", 0);
    }

    /**
     * Adds someone to a call's list, once.
     *
     * @throws RuntimeException When the list can't be written.
     */
    public static function add(string $directory, string $userId): void
    {
        $known = self::read($directory);

        // A call without a list stays without one: giving it one would close a call that was open when it was recorded.
        if ($known === null || in_array($userId, $known, true)) {
            return;
        }

        self::write($directory, $userId . "\n", FILE_APPEND);
    }

    /**
     * Takes someone off a call's list, when they opted out.
     *
     * @throws RuntimeException When the list can't be written.
     */
    public static function remove(string $directory, string $userId): void
    {
        $known = self::read($directory);

        if ($known === null || ! in_array($userId, $known, true)) {
            return;
        }

        self::start($directory, array_values(array_diff($known, [$userId])));
    }

    /**
     * Who was in a call, or null when it has no list.
     *
     * @return list<string>|null
     */
    public static function read(string $directory): ?array
    {
        $path = self::path($directory);

        if (! is_file($path)) {
            return null;
        }

        $text = @file_get_contents($path);

        // A list that can't be read is a list nobody is on: a call is never opened to everyone by mistake.
        return $text === false ? [] : array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $id) => $id !== ''));
    }

    /**
     * Whether someone may ask about a call: they were in it, or it has no list.
     */
    public static function allows(string $directory, ?string $userId): bool
    {
        $people = self::read($directory);

        return $people === null || ($userId !== null && in_array($userId, $people, true));
    }

    /**
     * @param int $flags FILE_APPEND, or 0 to replace the list.
     */
    private static function write(string $directory, string $text, int $flags): void
    {
        if (@file_put_contents(self::path($directory), $text, $flags | LOCK_EX) === false) {
            throw new RuntimeException('Could not save who was in the call.');
        }
    }

    private static function path(string $directory): string
    {
        return "{$directory}/" . self::FILE;
    }
}
