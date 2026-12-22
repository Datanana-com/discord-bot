<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Link;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Tests\Fixtures\FakeConsole;
use Throwable;

use function React\Async\await;
use function React\Async\delay;
use function React\Promise\resolve;

/**
 * A DM the Assistant asked the console for is sent to the person it names, only if the allowlist the bot has says so,
 * exactly as it was confirmed, and at most once. The console is a fake web server: what the bot asks it, and what it
 * does with what it is told.
 */
final class OutboundDmTest extends VoiceTestCase
{
    use ChatsInDirectMessages {
        fetchUser as private fetchUserFromTheTrait;
    }

    private const string KEY = 'k3y-with-ünicode and 0123abcd';

    private const string SPARTAN = '777';

    private const string DISCORD_ID = '1200000000000000042';

    private const string TEXT = "Hi Spartan, **call at 5?** @everyone <@555>\nSecond line.";

    private FakeConsole $console;

    private ?Throwable $fetchThrows = null;

    private string $stateFile;

    /** @var array<string, mixed> */
    private array $settings;

    /** @var int|list<array<string, mixed>> What the console lists as ready: a status, or the DMs. */
    private int|array $pending = [];

    /** @var array{0: int, 1: array<string, mixed>} What it answers to an acknowledgement. */
    private array $ackAnswer = [200, ['ok' => true, 'state' => 'sent']];

    /** @var list<list<string>> What the state file held for the DMs each time the console was told. */
    private array $rememberedWhenAcknowledged = [];

    /** @var list<array<string, mixed>> */
    private array $ackBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, self::KEY . "\n");
        $this->stateFile = "{$this->recordings}/state/console.json";
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => $this->stateFile, 'SKY_DISCORD_ID' => '555']);
        $this->settings = self::settings();
    }

    protected function tearDown(): void
    {
        // The console's connection to the bot is closed by the loop, not by the response: let it.
        delay(0.02);
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    /**
     * @param list<array{0: string, 1: string, 2: list<string>}> $people Discord ID, role and scopes.
     *
     * @return array<string, mixed>
     */
    private static function settings(array $people = [['555', 'sky', ['relay', 'todo', 'dm_out']], [self::SPARTAN, 'collaborator', ['todo', 'dm_out']], ['888', 'collaborator', ['todo']]]): array
    {
        return [
            'version' => 3,
            'config' => ['dm_relay' => true, 'dm_outbound' => true, 'paused' => false],
            'allowlist' => array_map(fn (array $p) => ['discord_id' => $p[0], 'label' => 'x', 'role' => $p[1], 'scopes' => $p[2], 'added_at' => 'x', 'added_by' => 'x'], $people),
        ];
    }

    /**
     * @param array<string, mixed> $with
     *
     * @return array<string, mixed>
     */
    private static function row(array $with = []): array
    {
        return ['id' => 4, 'to_id' => self::SPARTAN, 'text' => self::TEXT, 'text_hash' => hash('sha256', self::TEXT), ...$with];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function acknowledging(ServerRequestInterface $request): Response
    {
        // The message ID must already be written down when the console is told: that is what makes a crash here not send it twice.
        $this->rememberedWhenAcknowledged[] = array_values($this->remembered());
        $this->ackBodies[] = json_decode((string) $request->getBody(), true);

        return self::json(...$this->ackAnswer);
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();

        return match (true) {
            $request->getMethod() === 'GET' && str_starts_with($target, '/hmac/config') => self::json(200, $this->settings),
            $target === '/hmac/outdm?pending=1' => is_int($this->pending) ? self::json($this->pending, ['error' => 'x', 'code' => 'x']) : self::json(200, ['dms' => $this->pending]),
            $target === '/hmac/outdm/ack' => $this->acknowledging($request),
            default => self::json(404, ['error' => 'no route', 'code' => 'no_route']),
        };
    }

    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());
        $this->sending = resolve((object) ['id' => self::DISCORD_ID]);

        return $link;
    }

    /**
     * @return array<int, string> The DMs the bot remembers having sent and not told the console about.
     */
    private function remembered(): array
    {
        return is_file($this->stateFile) ? json_decode((string) file_get_contents($this->stateFile), true)['dms'] ?? [] : [];
    }

    private function countLogged(string $needle): int
    {
        return count(array_filter($this->logs->getRecords(), fn ($record) => str_contains($record->message . ' ' . json_encode($record->context), $needle)));
    }

    public function testSendsTheTextExactlyAsConfirmedInThePersonsDmAndTellsTheConsoleTheMessageId(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];

        await($link->outbound->deliver());

        // The fake DM asserts that mentions are disabled on every message, so the @everyone and <@555> ping no one.
        $this->assertSame([self::TEXT], $this->sent, 'No wrapper, no signature, no change.');
        $this->assertSame(['sent ' . self::SPARTAN], $this->events);
        $this->assertNull($this->sentReferences[0]);
        $this->assertSame([['id' => 4, 'message_id' => self::DISCORD_ID]], $this->ackBodies);
        $this->assertSame([], $this->remembered(), 'Acknowledged: nothing is remembered of it.');
        $this->assertSame(1, $this->countLogged('Sent an outbound DM'));
        $this->assertSame(0, $this->countLogged('Second line'), 'The words are never logged.');
    }

    public function testAttachesThePictureTheConsoleSendsAlongAndSendsTheWordsWithoutOneThatIsNoPng(): void
    {
        $link = $this->connect();
        $png = "\x89PNG\r\n\x1a\n" . 'bars';
        $this->pending = [self::row(['png' => base64_encode($png)])];

        await($link->outbound->deliver());

        $this->assertSame([['chart.png', $png]], array_map(fn (array $file) => [$file[0], $file[1]], $this->sentFiles[0]));

        $this->pending = [self::row(['id' => 5, 'png' => base64_encode('GIF89a')])];
        await($link->outbound->deliver());

        $this->assertSame([self::TEXT, self::TEXT], $this->sent);
        $this->assertSame([], $this->sentFiles[1]);
        $this->assertSame(1, $this->countLogged('picture that is not a PNG'));
    }

    public function testPollsEveryTenSecondsOnceTheBotIsReady(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];

        $link->start();
        $this->timers->elapse(10.0);
        $this->waitUntil(fn () => $this->sent !== [], 'the DM');

        $this->assertSame([self::TEXT], $this->sent);
    }

    public function testNeverSendsToSomeoneTheAllowlistDoesNotLetItSendTo(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['to_id' => '888'])];

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent, 'On the list, but without the scope dm_out.');
        $this->assertSame([['id' => 4, 'error' => 'recipient_not_allowed']], $this->ackBodies, 'The console is told, by a fixed code.');

        $this->ackBodies = [];
        $this->pending = [self::row(['id' => 5, 'to_id' => '999'])];
        await($link->outbound->deliver());

        $this->assertSame([], $this->sent, 'Not on the list at all.');
        $this->assertSame([['id' => 5, 'error' => 'recipient_not_allowed']], $this->ackBodies);
    }

    public function testSendsNothingBeforeTheConsolesSettingsHaveArrived(): void
    {
        $link = Link::for($this->discord);
        $this->pending = [self::row()];

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([['id' => 4, 'error' => 'recipient_not_allowed']], $this->ackBodies);
    }

    public function testTheScopeIsCheckedAgainWhenTheAllowlistChangedSinceTheConfirmation(): void
    {
        $link = $this->connect();
        $this->settings = self::settings([['555', 'sky', ['relay', 'todo']], [self::SPARTAN, 'collaborator', ['todo']]]);
        $this->settings['version'] = 4;
        await($link->settings->refresh());
        $this->pending = [self::row()];

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
    }

    public function testNeverSendsATextThatIsNotTheOneTheConsoleHashed(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['text' => self::TEXT . ' (changed)'])];

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([['id' => 4, 'error' => 'text_mismatch']], $this->ackBodies);
    }

    public function testNeverSendsWhatDiscordCouldNotTakeOrWhatIsEmpty(): void
    {
        $link = $this->connect();

        foreach ([['text' => str_repeat('x', 2001)], ['text' => '   '], ['text' => 5], ['to_id' => 5]] as $n => $with) {
            $text = $with['text'] ?? self::TEXT;
            $this->pending = [self::row(['id' => 10 + $n, 'text_hash' => hash('sha256', is_string($text) ? $text : ''), ...$with])];
            await($link->outbound->deliver());
        }

        $this->assertSame([], $this->sent);
        $this->assertSame([10, 11, 12, 13], array_column($this->ackBodies, 'id'));
        $this->assertSame(['refused'], array_values(array_unique(array_column($this->ackBodies, 'error'))));
    }

    public function testSendsTextOfExactlyTwoThousandCharacters(): void
    {
        $link = $this->connect();
        $text = str_repeat('é', 2000);
        $this->pending = [self::row(['text' => $text, 'text_hash' => hash('sha256', $text)])];

        await($link->outbound->deliver());

        $this->assertSame([$text], $this->sent);
    }

    public function testNeverNamesWhoGetsItBesidesTheRecipientTheConsoleListed(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['channel_id' => '1234', 'user' => '555', 'recipient' => '555'])];

        await($link->outbound->deliver());

        $this->assertSame(['sent ' . self::SPARTAN], $this->events, 'Only to_id, whatever else the row carries.');
    }

    public function testSendsTheDmOnceWhenItsAcknowledgementFails(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->ackAnswer = [500, ['code' => 'internal']];

        await($link->outbound->deliver());
        await($link->outbound->deliver());

        $this->assertSame([self::TEXT], $this->sent, 'Sent once, though the console keeps listing it.');
        $this->assertSame([4, 4], array_column($this->ackBodies, 'id'), 'Acknowledged again, meanwhile.');
        $this->assertSame([4 => self::DISCORD_ID], $this->remembered());

        $this->ackAnswer = [200, ['ok' => true]];
        $this->pending = [];
        await($link->outbound->deliver());

        $this->assertCount(1, $this->sent);
        $this->assertSame([], $this->remembered());
    }

    public function testSendsTheDmOnceWhenTheBotRestartsBeforeAcknowledgingIt(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->ackAnswer = [500, ['code' => 'internal']];
        await($link->outbound->deliver());

        // A new process: nothing is kept but the state file.
        Link::reset();
        $link = $this->connect();
        await($link->outbound->deliver());

        // The console still lists it (it never heard of the message), and the new process remembers it from the state file.
        $this->assertCount(1, $this->sent, 'Not sent again.');
        $this->assertSame([4 => self::DISCORD_ID], $this->remembered());

        $this->ackAnswer = [200, ['ok' => true]];
        $this->pending = [];
        await($link->outbound->deliver());

        $this->assertCount(1, $this->sent);
        $this->assertSame([], $this->remembered());
    }

    public function testWritesTheMessageIdDownBeforeTellingTheConsole(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];

        await($link->outbound->deliver());

        $this->assertSame([[self::DISCORD_ID]], $this->rememberedWhenAcknowledged);
    }

    public function testForgetsTheDmWhenTheConsoleWillNotTakeTheAnswerAnyMore(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->ackAnswer = [409, ['code' => 'not_ready']];

        await($link->outbound->deliver());

        $this->assertSame([self::TEXT], $this->sent);
        $this->assertSame([], $this->remembered(), 'Nothing left to acknowledge.');
    }

    public function testNeverTriesAgainWhenTheMessageCouldNotBeSent(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->sendError = new \RuntimeException('Cannot send messages to this user');

        await($link->outbound->deliver());

        $this->assertSame([['id' => 4, 'error' => 'send_failed']], $this->ackBodies, 'The console is told it failed, and does not list it again.');
        $this->assertSame([], $this->remembered());
        $this->assertSame(1, $this->countLogged('Could not send outbound DM 4'));
    }

    public function testSendsInTheOrderTheyWereConfirmedAndEachInItsOwnPersonsDm(): void
    {
        $link = $this->connect();
        $second = 'Second DM';
        $this->pending = [self::row(), self::row(['id' => 5, 'to_id' => '555', 'text' => $second, 'text_hash' => hash('sha256', $second)])];

        await($link->outbound->deliver());

        $this->assertSame(['sent ' . self::SPARTAN, 'sent 555'], $this->events);
        $this->assertSame([self::TEXT, $second], $this->sent);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function notThere(): array
    {
        return ['forbidden' => [403], 'missing' => [404], 'not implemented' => [501]];
    }

    #[DataProvider('notThere')]
    public function testAConsoleFromBeforeOutboundDmsMeansNothingToSendAndNoWarning(int $status): void
    {
        $link = $this->connect();
        $this->pending = $status;

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->loggedProblems());
    }

    public function testSaysSoWhenTheConsoleFailsToListThem(): void
    {
        $link = $this->connect();
        $this->pending = 500;

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(1, $this->countLogged('Could not list the outbound DMs to send: HTTP status 500'));
    }

    public function testTheirReplyIsAnOrdinaryDmHandledByTheRelaysOwnRules(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        await($link->outbound->deliver());
        $this->sent = [];
        $this->console->requests = [];

        // Spartan is a collaborator: the relay is for role sky with the scope relay only, so his reply is the bot's own chat.
        $this->write('Yes, 5 works', self::SPARTAN, 'Spartan');
        $this->waitUntil(fn () => $this->sent !== [], 'the chat answer');

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], array_values(array_filter($this->console->requests, fn (array $r) => str_starts_with($r['path'], '/hmac/relays'))), 'Not relayed to the Assistant.');
    }

    public function testTheOwnersReplyToAnOutboundDmIsRelayedToTheAssistantAsAlways(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['to_id' => '555'])];
        await($link->outbound->deliver());
        $this->console->requests = [];

        $this->write('Sky answers', '555');
        $this->waitUntil(fn () => $this->relayCalls() !== [], 'the relay');

        $this->assertCount(1, $this->relayCalls());
    }

    public function testIsSilentAboutAConsoleThatCannotBeReachedWhenListing(): void
    {
        $link = $this->connect();
        $this->console->close();

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->countLogged('Could not send the outbound DMs'));
    }

    public function testKeepsTheDmRememberedWhenTheConsoleGoesAwayBeforeTheAcknowledgement(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->console->response = function (ServerRequestInterface $request) {
            if ($request->getRequestTarget() === '/hmac/outdm/ack') {
                $this->console->close();

                return (new Deferred())->promise();
            }

            return $this->route($request);
        };

        await($link->outbound->deliver());

        $this->assertSame([self::TEXT], $this->sent);
        $this->assertSame([4 => self::DISCORD_ID], $this->remembered(), 'Still remembered, so that the next poll only acknowledges.');
    }

    public function testIsSilentWhenTheConsoleGoesAwayBeforeAFailureIsReported(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['to_id' => '888'])];
        $this->console->response = function (ServerRequestInterface $request) {
            if ($request->getRequestTarget() === '/hmac/outdm/ack') {
                $this->console->close();

                return (new Deferred())->promise();
            }

            return $this->route($request);
        };

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->countLogged('Could not send the outbound DMs'));
    }

    public function testSkipsARowWithoutANumberAndSaysSo(): void
    {
        $link = $this->connect();
        $this->pending = [self::row(['id' => 'four']), 'junk'];

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->ackBodies);
        $this->assertSame(1, $this->countLogged('cannot be sent'));
    }

    public function testDoesNotAcknowledgeWhenDiscordGivesNoMessageId(): void
    {
        $link = $this->connect();
        $this->sending = resolve(null);
        $this->pending = [self::row()];

        await($link->outbound->deliver());

        $this->assertSame([self::TEXT], $this->sent);
        $this->assertSame([], $this->ackBodies, 'The console ends it as maybe sent.');
        $this->assertSame([], $this->remembered());
        $this->assertSame(1, $this->countLogged('Discord gave no message ID'));
    }

    public function testSaysSoWhenTheConsoleWillNotTakeAnAcknowledgementAndKeepsIt(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->ackAnswer = [500, ['code' => 'internal']];

        await($link->outbound->deliver());

        $this->assertSame(1, $this->countLogged('Could not acknowledge outbound DM 4: HTTP status 500'));
    }

    public function testSaysSoWhenSomethingBreaksWhileSending(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];
        $this->fetchThrows = new \RuntimeException('boom');

        await($link->outbound->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(1, $this->countLogged('Could not send the outbound DMs: boom'));
    }

    public function testAsksOnlyOnceAtATime(): void
    {
        $link = $this->connect();
        $this->pending = [self::row()];

        $first = $link->outbound->deliver();
        $second = $link->outbound->deliver();
        await($first);
        await($second);

        $this->assertCount(1, $this->sent);
    }

    protected function fetchUser(string $id): PromiseInterface
    {
        if ($this->fetchThrows !== null) {
            throw $this->fetchThrows;
        }

        return $this->fetchUserFromTheTrait($id);
    }

    /**
     * @return list<array{method: string, path: string, headers: array<string, string>, body: string}>
     */
    private function relayCalls(): array
    {
        return array_values(array_filter($this->console->requests, fn (array $r) => $r['method'] === 'POST' && $r['path'] === '/hmac/relays'));
    }
}
