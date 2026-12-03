<?php

declare(strict_types=1);

namespace App\Console;

use App\Assistant\Forward;
use App\Assistant\OutboundDms;
use App\Assistant\OwnerNotices;
use App\Assistant\Progress;
use App\Assistant\Relay;
use App\Assistant\Todo;
use Discord\Discord;

/**
 * The bot's side of the bot console: one signed client and what polls it.
 *
 * Settings every 30 seconds, the relays to post every 10, the requests' status changes every 60, the owner notices every 30, the outbound DMs every 10. They start when
 * the bot is ready, so that an answer still open when the bot restarted is delivered without waiting for a DM.
 * Without BOT_CONSOLE_URL and a readable key there is no link: the bot does what it did before there was a console.
 */
final class Link
{
    private const float SETTINGS_SECONDS = 30.0;

    private const float RELAYS_SECONDS = 10.0;

    private const float REQUESTS_SECONDS = 60.0;

    private const float NOTICES_SECONDS = 30.0;

    private const float OUTBOUND_SECONDS = 10.0;

    private static ?self $current = null;

    /** Whether the console turned out not to be set up: asked once, so that a missing key is one warning, not one a DM. */
    private static bool $absent = false;

    private function __construct(
        public readonly Settings $settings,
        public readonly Relay $relay,
        public readonly Todo $todo,
        public readonly Progress $progress,
        public readonly OwnerNotices $notices,
        public readonly OutboundDms $outbound,
        public readonly Forward $forward,
        private readonly Discord $discord,
    ) {
    }

    /**
     * The link to the console, or null when there is none.
     */
    public static function for(Discord $discord): ?self
    {
        if (self::$current !== null || self::$absent) {
            return self::$current;
        }

        $log = fn (string $level, string $message, array $context = []) => $discord->getLogger()->log($level, $message, $context);
        $client = Client::fromEnv($log);

        if (! $client->configured()) {
            self::$absent = true;

            return null;
        }

        $settings = new Settings($client, $log);
        $state = State::fromEnv($log);

        $relay = new Relay($client, $settings, $state, $discord, $log);

        return self::$current = new self($settings, $relay, new Todo($client, $state, $discord, $log), new Progress($client, $settings, $log), new OwnerNotices($client, $settings, $state, $discord, $log), new OutboundDms($client, $settings, $state, $discord, $log, $relay), new Forward($client, $settings, $state, $log), $discord);
    }

    /**
     * Forgets the link, and with it what it knows of the console.
     */
    public static function reset(): void
    {
        self::$current = null;
        self::$absent = false;
    }

    /**
     * Fetches the settings, and from then on polls the console.
     */
    public function start(): void
    {
        $loop = $this->discord->getLoop();

        $this->settings->refresh();
        $loop->addPeriodicTimer(self::SETTINGS_SECONDS, fn () => $this->settings->refresh());
        $loop->addPeriodicTimer(self::RELAYS_SECONDS, fn () => $this->relay->deliver());
        $loop->addPeriodicTimer(self::REQUESTS_SECONDS, fn () => $this->todo->poll());
        $loop->addPeriodicTimer(self::NOTICES_SECONDS, fn () => $this->notices->deliver());
        $loop->addPeriodicTimer(self::OUTBOUND_SECONDS, fn () => $this->outbound->deliver());
    }
}
