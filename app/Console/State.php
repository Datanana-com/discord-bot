<?php

declare(strict_types=1);

namespace App\Console;

use Closure;
use Throwable;

/**
 * What the bot keeps of its dealings with the console across a restart: how far it read the requests' status
 * changes, and which relays and owner notices it already posted but could not acknowledge yet, so that each is posted once, and
 * which outbound DMs were sent but not acknowledged yet, with the ID Discord gave them, and when each person was last
 * sent a DM by the Assistant (the window in which their replies are forwarded).
 *
 * Only numbers: no text of any message. It is a small JSON file, replaced whole (private to the bot's user).
 */
final class State
{
    /** @var array{cursor: int|null, posted: list<int>, notices: list<int>, dms: array<int, string>, contacted: array<string, int>}|null */
    private ?array $data = null;

    /**
     * @param string $file Where it is kept, or empty to keep it in memory only.
     * @param Closure(string, string): void $log
     */
    public function __construct(private readonly string $file, private readonly Closure $log)
    {
    }

    /**
     * @param Closure(string, string): void $log
     */
    public static function fromEnv(Closure $log): self
    {
        return new self((string) env('BOT_CONSOLE_STATE_FILE', 'databases/console-state.json'), $log);
    }

    /**
     * The last status change that was handled, or null when none was: the bot starts from now.
     */
    public function cursor(): ?int
    {
        return $this->load()['cursor'];
    }

    public function setCursor(int $cursor): void
    {
        $this->load();
        $this->data['cursor'] = $cursor;
        $this->save();
    }

    /**
     * Whether the relay's answer was already posted in Discord.
     */
    public function posted(int $relay): bool
    {
        return in_array($relay, $this->load()['posted'], true);
    }

    public function markPosted(int $relay): void
    {
        if (! $this->posted($relay)) {
            $this->data['posted'][] = $relay;
            $this->save();
        }
    }

    /**
     * The console knows the relay is delivered: it is not remembered any longer.
     */
    public function forgetPosted(int $relay): void
    {
        $this->load();
        $this->data['posted'] = array_values(array_diff($this->data['posted'], [$relay]));
        $this->save();
    }

    /**
     * Whether the owner notice was already sent in Discord.
     */
    public function noticePosted(int $notice): bool
    {
        return in_array($notice, $this->load()['notices'], true);
    }

    public function markNoticePosted(int $notice): void
    {
        if (! $this->noticePosted($notice)) {
            $this->data['notices'][] = $notice;
            $this->data['notices'] = array_slice($this->data['notices'], -200);
            $this->save();
        }
    }

    /**
     * The console knows the notice is delivered: it is not remembered any longer.
     */
    public function forgetNoticePosted(int $notice): void
    {
        $this->load();
        $this->data['notices'] = array_values(array_diff($this->data['notices'], [$notice]));
        $this->save();
    }

    /**
     * The outbound DM was sent in Discord, and this is the ID Discord gave it: kept until the console has been told.
     */
    public function markDmSent(int $dm, string $messageId): void
    {
        $this->load();
        $this->data['dms'][$dm] = $messageId;
        $this->data['dms'] = array_slice($this->data['dms'], -200, preserve_keys: true);
        $this->save();
    }

    /**
     * @return array<int, string> The outbound DMs sent whose acknowledgement is still due, by number, with their Discord message IDs.
     */
    public function dmsSent(): array
    {
        return $this->load()['dms'];
    }

    /**
     * The console knows the outbound DM went out: it is not remembered any longer.
     */
    public function forgetDmSent(int $dm): void
    {
        $this->load();
        unset($this->data['dms'][$dm]);
        $this->save();
    }

    /**
     * The Assistant just sent this person a DM: their replies may be forwarded for a while. Only the time is kept.
     */
    public function markContacted(string $userId): void
    {
        $this->load();
        $this->data['contacted'][$userId] = time();
        $this->data['contacted'] = array_slice(array_filter($this->data['contacted'], fn (int $at) => $at > time() - 7 * 86400), -200, preserve_keys: true);
        $this->save();
    }

    /**
     * Whether the Assistant sent this person a DM in the last $seconds.
     */
    public function contactedWithin(string $userId, int $seconds): bool
    {
        return ($this->load()['contacted'][$userId] ?? 0) > time() - $seconds;
    }

    /**
     * @return array{cursor: int|null, posted: list<int>, notices: list<int>, dms: array<int, string>, contacted: array<string, int>}
     */
    private function load(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $this->data = ['cursor' => null, 'posted' => [], 'notices' => [], 'dms' => [], 'contacted' => []];
        $json = $this->file === '' ? false : @file_get_contents($this->file);
        $decoded = $json === false ? null : json_decode($json, true);

        if (is_array($decoded)) {
            $cursor = $decoded['cursor'] ?? null;
            $this->data = [
                'cursor' => is_int($cursor) ? $cursor : null,
                'posted' => array_values(array_filter($decoded['posted'] ?? [], is_int(...))),
                'notices' => array_values(array_filter($decoded['notices'] ?? [], is_int(...))),
                'dms' => self::dms($decoded['dms'] ?? []),
                'contacted' => array_filter(is_array($decoded['contacted'] ?? null) ? $decoded['contacted'] : [], fn ($at, $user) => is_int($at) && is_string($user) || is_int($at) && is_int($user), ARRAY_FILTER_USE_BOTH),
            ];
        }

        return $this->data;
    }

    /**
     * @return array<int, string>
     */
    private static function dms(mixed $saved): array
    {
        $dms = [];

        foreach (is_array($saved) ? $saved : [] as $dm => $messageId) {
            if (is_int($dm) && is_string($messageId) && preg_match('~^[0-9]{15,22}\z~', $messageId) === 1) {
                $dms[$dm] = $messageId;
            }
        }

        return $dms;
    }

    private function save(): void
    {
        if ($this->file === '') {
            return;
        }

        try {
            $directory = dirname($this->file);

            if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new \RuntimeException('its folder could not be created');
            }

            $temporary = $this->file . '.tmp';

            if (@file_put_contents($temporary, json_encode($this->data, JSON_THROW_ON_ERROR)) === false || ! @chmod($temporary, 0600) || ! @rename($temporary, $this->file)) {
                throw new \RuntimeException('it could not be written');
            }
        } catch (Throwable $e) {
            ($this->log)('warning', 'Could not save the console state: ' . $e->getMessage());
        }
    }
}
