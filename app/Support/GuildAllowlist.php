<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which servers the bot works in: the ones in ALLOWED_GUILDS, a list of server IDs, or all of them when
 * there is no list. The bot can be added to any server by anyone with its invite link, and every server
 * it is in can use its Claude subscription, so a list lets its owner say which ones may.
 */
final class GuildAllowlist
{
    /**
     * @param list<string> $ids The allowed servers' IDs. None means every server is.
     */
    private function __construct(private readonly array $ids, private readonly int $mistakes = 0)
    {
    }

    public static function fromEnv(): self
    {
        $entries = preg_split('/[\s,]+/', (string) env('ALLOWED_GUILDS', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // One entry that is not a server ID and the whole list is not trusted: with the typo dropped, the bot would
        // leave the server whose ID was the one mistyped. It works everywhere until the list is right.
        $mistakes = count(array_filter($entries, fn (string $entry) => ! ctype_digit($entry)));

        return $mistakes > 0 ? new self([], $mistakes) : new self(array_values(array_unique($entries)));
    }

    /**
     * Whether there is a list at all.
     */
    public function isSet(): bool
    {
        return $this->ids !== [];
    }

    /**
     * Whether the bot works in the server. A message or command outside of one (a direct message) has none to ask about.
     */
    public function allows(?string $guildId): bool
    {
        return $guildId === null || ! $this->isSet() || in_array($guildId, $this->ids, true);
    }

    /**
     * How many entries of ALLOWED_GUILDS are not a server ID. Then there is no list.
     */
    public function mistakes(): int
    {
        return $this->mistakes;
    }

    /**
     * How many servers are listed. For logs: the IDs themselves are not.
     */
    public function count(): int
    {
        return count($this->ids);
    }
}
