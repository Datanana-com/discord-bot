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
    private function __construct(private readonly array $ids)
    {
    }

    public static function fromEnv(): self
    {
        $entries = preg_split('/[\s,]+/', (string) env('ALLOWED_GUILDS', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Anything that is not a server ID is left out: a typo must not shut a server out of its bot by accident,
        // and a list with only typos is no list.
        return new self(array_values(array_unique(array_filter($entries, ctype_digit(...)))));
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
     * How many servers are listed. For logs: the IDs themselves are not.
     */
    public function count(): int
    {
        return count($this->ids);
    }
}
