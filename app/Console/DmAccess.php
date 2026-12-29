<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\GuildAllowlist;
use Discord\Discord;

/**
 * Who the bot answers in a direct message, commands included. With a console that is the people on its allowlist,
 * whatever their role and scopes, and Sky (SKY_DISCORD_ID). Before the first copy of the list arrives, or when the
 * console cannot be used, only Sky is. Without a console and without a read-only server it is everyone.
 */
final class DmAccess
{
    public static function allows(Discord $discord, string $userId): bool
    {
        $sky = (string) env('SKY_DISCORD_ID', '');

        if ($sky !== '' && $userId === $sky) {
            return true;
        }

        if ((string) env('BOT_CONSOLE_URL', '') === '' && ! GuildAllowlist::fromEnv()->isLocked()) {
            return true;
        }

        return Link::for($discord)?->settings->allows($userId) ?? false;
    }
}
