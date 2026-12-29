<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which servers the bot works in: the ones in ALLOWED_GUILDS, a list of server IDs, or all of them when
 * there is no list. The bot can be added to any server by anyone with its invite link, and every server
 * it is in can use its Claude subscription, so a list lets its owner say which ones may.
 *
 * READ_ONLY_GUILDS names the servers the bot stays in without working in them, so that it can be read from there
 * with its token. With one named the bot is locked: it works in the listed servers only, and in none without a list.
 */
final class GuildAllowlist
{
    /**
     * @param list<string> $ids The allowed servers' IDs. None means every server is, unless the bot is locked.
     * @param list<string> $readOnly The IDs of the servers it only stays in.
     */
    private function __construct(
        private readonly array $ids,
        private readonly int $mistakes,
        private readonly array $readOnly,
        private readonly int $readOnlyMistakes,
        private readonly bool $locked,
    ) {
    }

    public static function fromEnv(): self
    {
        [$ids, $mistakes] = self::read('ALLOWED_GUILDS');
        [$readOnly, $readOnlyMistakes] = self::read('READ_ONLY_GUILDS');

        // One entry that is not a server ID and the whole list is not trusted: with the typo dropped, the bot would
        // leave the server whose ID was the one mistyped. It works everywhere until the list is right, or nowhere
        // when the bot is locked: a typo must not open a read-only server.
        return new self($mistakes > 0 ? [] : $ids, $mistakes, $readOnly, $readOnlyMistakes, $readOnly !== [] || $readOnlyMistakes > 0);
    }

    /**
     * The server IDs in a variable, and how many of its entries are not one.
     *
     * @return array{list<string>, int}
     */
    private static function read(string $variable): array
    {
        $entries = preg_split('/[\s,]+/', (string) env($variable, ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ids = array_values(array_unique(array_filter($entries, ctype_digit(...))));

        return [$ids, count(array_filter($entries, fn (string $entry) => ! ctype_digit($entry)))];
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
        if ($guildId === null) {
            return true;
        }

        if ($this->locked) {
            return in_array($guildId, $this->ids, true) && ! $this->isReadOnly($guildId);
        }

        return ! $this->isSet() || in_array($guildId, $this->ids, true);
    }

    /**
     * Whether READ_ONLY_GUILDS names anything, mistyped or not.
     */
    public function isLocked(): bool
    {
        return $this->locked;
    }

    /**
     * Whether the bot only stays in the server.
     */
    public function isReadOnly(string $guildId): bool
    {
        return in_array($guildId, $this->readOnly, true);
    }

    /**
     * Whose members to load. A locked bot loads those of the servers it works in only: a read-only server can have
     * tens of thousands, and the bot has no use for them.
     *
     * @return bool|list<string>
     */
    public function membersToLoad(): bool|array
    {
        return $this->locked ? array_values(array_diff($this->ids, $this->readOnly)) : true;
    }

    /**
     * How many entries of ALLOWED_GUILDS are not a server ID. Then there is no list.
     */
    public function mistakes(): int
    {
        return $this->mistakes;
    }

    /**
     * How many entries of READ_ONLY_GUILDS are not a server ID.
     */
    public function readOnlyMistakes(): int
    {
        return $this->readOnlyMistakes;
    }

    /**
     * How many servers are listed. For logs: the IDs themselves are not.
     */
    public function count(): int
    {
        return count($this->ids);
    }

    /**
     * How many of the listed servers the bot works in.
     */
    public function workingCount(): int
    {
        return count(array_diff($this->ids, $this->readOnly));
    }

    /**
     * How many servers are read-only. For logs.
     */
    public function readOnlyCount(): int
    {
        return count($this->readOnly);
    }
}
