<?php

declare(strict_types=1);

namespace App\Console;

use Closure;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * The console's allowlist and switches, as the bot last got them (polled), so that a DM is routed at once.
 *
 * It is only a faster answer: the console checks the allowlist, the scope, `dm_relay`, `paused` and the caps
 * itself on every write, and wins. A poll that fails keeps the last copy that worked. Before the first copy
 * arrives nobody is known, so only Sky is answered in a DM (see DmAccess).
 */
final class Settings
{
    private ?int $version = null;

    private bool $relayOn = false;

    /** @var array<string, array{role: string, scopes: list<string>}> */
    private array $allowlist = [];

    private bool $fetching = false;

    /**
     * @param Closure(string, string): void $log
     */
    public function __construct(private readonly Client $client, private readonly Closure $log)
    {
    }

    /**
     * Whether the person is on the allowlist at all, whatever their role and scopes. Nobody is until the first copy arrives.
     */
    public function allows(string $userId): bool
    {
        return isset($this->allowlist[$userId]);
    }

    /**
     * Whether the person may relay their DMs: role sky, scope relay, and the relay switched on.
     */
    public function relays(string $userId): bool
    {
        $entry = $this->allowlist[$userId] ?? null;

        return $this->relayOn && $entry !== null && self::isSkyEntry($userId, $entry) && in_array('relay', $entry['scopes'], true);
    }

    /**
     * Whether an answer for this person's relay may still be posted: they are still on the allowlist with role sky
     * and the scope relay. Not `dm_relay`: an answer already earned is delivered though the relay was switched off.
     * Before the first copy of the settings arrives nobody is on the list, so nothing is posted.
     */
    public function mayReceive(string $userId): bool
    {
        $entry = $this->allowlist[$userId] ?? null;

        return $entry !== null && self::isSkyEntry($userId, $entry) && in_array('relay', $entry['scopes'], true);
    }

    /**
     * The one person a notice from the Assistant goes to: the only one on the allowlist with role sky and the scope relay.
     * Null when there is none or more than one: a notice is then held, never sent to a guess. The notice itself names nobody.
     */
    public function owner(): ?string
    {
        $owners = array_keys(array_filter($this->allowlist, fn (array $entry, int|string $id) => self::isSkyEntry((string) $id, $entry) && in_array('relay', $entry['scopes'], true), ARRAY_FILTER_USE_BOTH));

        return count($owners) === 1 ? (string) $owners[0] : null;
    }

    /**
     * Whether the Assistant may send this person a DM: they are on the allowlist with the scope dm_out.
     * The console checks it when the DM is made and again when it is confirmed; this is the bot's own check, last, just before sending.
     * Before the first copy of the settings arrives nobody is on the list, so nothing is sent.
     */
    public function mayMessage(string $userId): bool
    {
        return in_array('dm_out', $this->allowlist[$userId]['scopes'] ?? [], true);
    }

    /**
     * Whether the person may add to-dos. Unknown until the first copy arrives.
     */
    public function todos(string $userId): bool
    {
        return in_array('todo', $this->allowlist[$userId]['scopes'] ?? [], true);
    }

    /**
     * Whether the person is Sky, by the allowlist's role. Unknown until the first copy arrives: then nobody is.
     */
    public function isSky(string $userId): bool
    {
        $entry = $this->allowlist[$userId] ?? null;

        return $entry !== null && self::isSkyEntry($userId, $entry);
    }

    /**
     * Whether an allowlist entry is Sky: the role sky, and the Discord ID the bot is told is Sky's (SKY_DISCORD_ID).
     * The console lets one person hold the role; the bot does not rely on that alone, and with no ID set nobody is Sky.
     *
     * @param array{role: string, scopes: list<string>} $entry
     */
    private static function isSkyEntry(string $userId, array $entry): bool
    {
        $sky = (string) env('SKY_DISCORD_ID', '');

        return $entry['role'] === 'sky' && $sky !== '' && $sky === $userId;
    }

    /**
     * Whether the person may be told how far features are from going live: the scope `progress`, whatever their role.
     * Unknown until the first copy arrives, so nobody is told anything before then.
     */
    public function progress(string $userId): bool
    {
        return in_array('progress', $this->allowlist[$userId]['scopes'] ?? [], true);
    }

    /**
     * Whether the person's replies to the Assistant's DMs may be forwarded to it as data: the scope `forward`, and never Sky
     * or anyone with the role sky (Sky has the relay). Unknown until the first copy arrives, so nothing is forwarded before then.
     */
    public function forwards(string $userId): bool
    {
        $entry = $this->allowlist[$userId] ?? null;

        return $entry !== null && $entry['role'] !== 'sky' && ! $this->isSky($userId) && in_array('forward', $entry['scopes'], true);
    }

    /**
     * Fetches the settings. One fetch at a time; it never rejects.
     *
     * @return PromiseInterface<null>
     */
    public function refresh(): PromiseInterface
    {
        if ($this->fetching) {
            return resolve(null);
        }

        $this->fetching = true;

        return $this->client->get('/hmac/config' . ($this->version === null ? '' : "?since={$this->version}"))
            ->then(function (array $answer) {
                if ($answer['status'] === 304) {
                    return;
                }

                if ($answer['status'] !== 200) {
                    ($this->log)('warning', "Could not get the console's settings: HTTP status {$answer['status']}");

                    return;
                }

                $this->take($answer['body']);
            })
            // An unreachable console is logged once by the client, when it goes down.
            ->catch(fn (ConsoleUnreachableException $e) => null)
            ->finally(function () {
                $this->fetching = false;
            });
    }

    /**
     * @param array<string, mixed> $body
     */
    private function take(array $body): void
    {
        // An answer without a version is not the console's settings: the copy it has stays.
        if (! is_int($body['version'] ?? null)) {
            ($this->log)('warning', "Could not get the console's settings: the answer is not settings.");

            return;
        }

        $allowlist = [];

        foreach ((array) ($body['allowlist'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['discord_id'] ?? null)) {
                $allowlist[$entry['discord_id']] = [
                    'role' => (string) ($entry['role'] ?? ''),
                    'scopes' => array_values(array_filter((array) ($entry['scopes'] ?? []), is_string(...))),
                ];
            }
        }

        $this->allowlist = $allowlist;
        $this->relayOn = ($body['config']['dm_relay'] ?? false) === true;
        $this->version = $body['version'];
    }
}
