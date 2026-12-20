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

use function React\Async\await;
use function React\Async\delay;

/**
 * A notice an agent asked the console for is sent to the owner in a DM, and only there. The console is a fake web
 * server: what the bot asks it, and what it does with what it is told.
 */
final class OwnerNoticeTest extends VoiceTestCase
{
    use ChatsInDirectMessages {
        fetchUser as private fetchUserFromTheTrait;
    }

    private const string KEY = 'k3y-with-ünicode and 0123abcd';

    private const string URL = 'https://console.example:8443/#poke-41';

    private const string CONTENT = "Notice from the Assistant: A build needs a decision.\n" . self::URL . "\nThis is only a notice. Nothing you write back to it approves anything.";

    private FakeConsole $console;

    /** Set to make opening the DM channel throw at once, as a bug in the bot would. */
    private ?\Throwable $fetchThrows = null;

    /** @var list<list<int>> What the state file held each time the console was told. */
    private array $rememberedWhenAcknowledged = [];

    private string $stateFile;

    /** @var array<string, mixed> */
    private array $settings;

    /** @var int|list<array<string, mixed>|string> What the console lists as ready: a status, or the notices. */
    private int|array $pending = [];

    /** @var array{0: int, 1: array<string, mixed>} What it answers to an acknowledgement. */
    private array $ackAnswer = [200, ['ok' => true, 'state' => 'delivered']];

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
    private static function settings(array $people = [['555', 'sky', ['relay', 'todo']]]): array
    {
        return [
            'version' => 3,
            'config' => ['dm_relay' => true, 'paused' => false],
            'allowlist' => array_map(fn (array $p) => ['discord_id' => $p[0], 'label' => 'x', 'role' => $p[1], 'scopes' => $p[2], 'added_at' => 'x', 'added_by' => 'x'], $people),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function notice(array $with = []): array
    {
        return ['id' => 3, 'text' => 'A build needs a decision.', 'poke' => 41, 'url' => self::URL, ...$with];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    protected function fetchUser(string $id): PromiseInterface
    {
        if ($this->fetchThrows !== null) {
            throw $this->fetchThrows;
        }

        return $this->fetchUserFromTheTrait($id);
    }

    private function acknowledging(): Response
    {
        // The notice must already be written down when the console is told: that is what makes a crash here repeat it once.
        $this->rememberedWhenAcknowledged[] = $this->remembered();

        return self::json(...$this->ackAnswer);
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();

        return match (true) {
            $request->getMethod() === 'GET' && str_starts_with($target, '/hmac/config') => self::json(200, $this->settings),
            $target === '/hmac/notices?pending=1' => is_int($this->pending) ? self::json($this->pending, ['error' => 'x', 'code' => 'x']) : self::json(200, ['notices' => $this->pending]),
            $target === '/hmac/notices/ack' => $this->acknowledging(),
            default => self::json(404, ['error' => 'no route', 'code' => 'no_route']),
        };
    }

    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());

        return $link;
    }

    /**
     * @return list<int>
     */
    private function acknowledged(): array
    {
        $acks = array_filter($this->console->requests, fn (array $request) => $request['path'] === '/hmac/notices/ack');

        return array_values(array_map(fn (array $request) => json_decode($request['body'], true)['id'], $acks));
    }

    /**
     * @return list<int> The notices the bot remembers having sent.
     */
    private function remembered(): array
    {
        return is_file($this->stateFile) ? json_decode((string) file_get_contents($this->stateFile), true)['notices'] : [];
    }

    private function countLogged(string $needle): int
    {
        return count(array_filter($this->logs->getRecords(), fn ($record) => str_contains($record->message . ' ' . json_encode($record->context), $needle)));
    }

    public function testSendsTheNoticeInTheOwnersDmAsAMessageThatMentionsNoOne(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];

        await($link->notices->deliver());

        // The fake DM asserts that mentions are disabled on every message.
        $this->assertSame([self::CONTENT], $this->sent);
        $this->assertSame(['sent 555'], $this->events);
        $this->assertNull($this->sentReferences[0], 'A notice answers nothing: it is not a reply.');
        $this->assertSame([], $this->sentFiles[0]);
        $this->assertSame([3], $this->acknowledged());
        $this->assertSame([], $this->remembered(), 'Acknowledged: nothing is remembered of it.');
    }

    public function testPollsEveryThirtySecondsOnceTheBotIsReady(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];

        $link->start();
        $this->timers->elapse(30.0);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame([self::CONTENT], $this->sent);
    }

    public function testNeverSendsToWhoeverTheNoticeNames(): void
    {
        $this->settings = self::settings([['555', 'sky', ['relay']], ['777', 'collaborator', ['relay', 'todo']], ['888', 'sky', ['todo']]]);
        $link = $this->connect();
        $this->pending = [self::notice(['author_id' => '777', 'recipient' => '777', 'user' => '888', 'channel_id' => '1234'])];

        await($link->notices->deliver());

        $this->assertSame(['sent 555'], $this->events, 'Only the owner, whatever else the notice carries.');
    }

    /**
     * @return array<string, array{list<array{0: string, 1: string, 2: list<string>}>}>
     */
    public static function noOneOwner(): array
    {
        return [
            'nobody on the list' => [[]],
            'a sky that is not the ID the bot is told is Sky' => [[['777', 'sky', ['relay']]]],
            'a sky without the relay scope' => [[['555', 'sky', ['todo']]]],
            'a collaborator with the relay scope' => [[['555', 'collaborator', ['relay']]]],
        ];
    }

    /**
     * @param list<array{0: string, 1: string, 2: list<string>}> $people
     */
    #[DataProvider('noOneOwner')]
    public function testHoldsTheNoticeWhenThereIsNotExactlyOneOwner(array $people): void
    {
        $this->settings = self::settings($people);
        $link = $this->connect();
        $this->pending = [self::notice()];

        await($link->notices->deliver());
        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->acknowledged(), 'Not acknowledged: the console still has it.');
        $this->assertSame(1, $this->countLogged('Held back notice 3'), 'Said once.');
    }

    public function testHoldsTheNoticeWhenTheBotIsToldNoIdForSky(): void
    {
        $this->setEnv(['SKY_DISCORD_ID' => '']);
        $link = $this->connect();
        $this->pending = [self::notice()];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->acknowledged());
    }

    public function testSendsToTheIdTheBotIsToldIsSkyWhenAnotherEntryHoldsTheRoleToo(): void
    {
        $this->settings = self::settings([['555', 'sky', ['relay']], ['777', 'sky', ['relay']]]);
        $link = $this->connect();
        $this->pending = [self::notice()];

        await($link->notices->deliver());

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('777', $this->dms);
    }

    public function testHoldsEverythingUntilTheConsolesSettingsHaveArrived(): void
    {
        $link = Link::for($this->discord);
        $this->pending = [self::notice()];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
    }

    public function testWritesTheNoticeDownBeforeTellingTheConsole(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];

        await($link->notices->deliver());

        $this->assertSame([[3]], $this->rememberedWhenAcknowledged);
    }

    public function testSendsTextOfExactlyFourHundredCharacters(): void
    {
        $link = $this->connect();
        $text = str_repeat('x', 400);
        $this->pending = [self::notice(['text' => $text])];

        await($link->notices->deliver());

        $this->assertSame(["Notice from the Assistant: {$text}\n" . self::URL . "\nThis is only a notice. Nothing you write back to it approves anything."], $this->sent);
    }

    private const string DIGEST = "Sky asks:\npoke 12: Pick the pack price https://console.example:8443/#poke-12\npoke 30: Approve the release https://console.example:8443/#poke-30\n4 waiting behind.";

    public function testDigestRowIsSentWithoutTheGenericPokeZeroLink(): void
    {
        $link = $this->connect();
        // The console lists the digest as poke 0, with the generic address it gives every notice.
        $this->pending = [self::notice(['text' => self::DIGEST, 'poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame(["Notice from the Assistant: " . self::DIGEST . "\nThis is only a notice. Nothing you write back to it approves anything."], $this->sent);
        $this->assertStringNotContainsString('#poke-0', $this->sent[0]);
        $this->assertSame([3], $this->acknowledged());
    }

    public function testNormalRowKeepsItsLinkEvenAtPokeZero(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame(["Notice from the Assistant: A build needs a decision.\nhttps://console.example:8443/#poke-0\nThis is only a notice. Nothing you write back to it approves anything."], $this->sent);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function notDigests(): array
    {
        return [
            'poke is not 0' => [self::DIGEST, 41],
            'a link inside a title' => ["Sky asks:\npoke 12: see https://evil.example/x https://console.example:8443/#poke-12\n1 waiting behind.", 0],
            'a link that is not a poke address' => ["Sky asks:\npoke 12: Pick https://evil.example/x\n1 waiting behind.", 0],
            'four asks' => ["Sky asks:\n" . str_repeat("poke 1: a https://console.example:8443/#poke-1\n", 4) . '1 waiting behind.', 0],
            'other words' => ["Hello\npoke 12: Pick https://console.example:8443/#poke-12\n1 waiting behind.", 0],
        ];
    }

    #[DataProvider('notDigests')]
    public function testOnlyTheDigestMayCarryLinksInItsWords(string $text, int $poke): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['text' => $text, 'poke' => $poke, 'url' => 'https://console.example:8443/#poke-' . $poke])];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->acknowledged());
        $this->assertSame(1, $this->countLogged('cannot be posted'));
    }

    public function testRowOfTheDigestLaneIsSentWithoutTheGenericLinkWhateverItsWordsLookLike(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['lane' => 'digest', 'text' => 'Two asks wait.', 'poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame(["Notice from the Assistant: Two asks wait.\nThis is only a notice. Nothing you write back to it approves anything."], $this->sent);
    }

    public function testRowOfTheDigestLaneMayLinkOnlyOnItsAskLines(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['lane' => 'digest', 'text' => "One ask:\nsee https://evil.example/x\npoke 12: Pick https://console.example:8443/#poke-12", 'poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(1, $this->countLogged('cannot be posted'));
    }

    public function testTheLaneWinsOverTheShapeOfTheWords(): void
    {
        $link = $this->connect();
        // The words and the poke look like the digest, but the console says it is a normal notice: it is one.
        $this->pending = [self::notice(['lane' => 'normal', 'text' => self::DIGEST, 'poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent, 'A normal notice may not carry links in its words.');

        $this->pending = [self::notice(['id' => 4, 'lane' => 'normal', 'text' => 'A build needs a decision.', 'poke' => 0, 'url' => 'https://console.example:8443/#poke-0'])];

        await($link->notices->deliver());

        $this->assertSame(["Notice from the Assistant: A build needs a decision.\nhttps://console.example:8443/#poke-0\nThis is only a notice. Nothing you write back to it approves anything."], $this->sent);
    }

    public function testForgetsTheNoticeWhenTheConsoleHasNoSuchNoticeAnyMore(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->ackAnswer = [404, ['code' => 'not_found']];

        await($link->notices->deliver());

        $this->assertSame([self::CONTENT], $this->sent);
        $this->assertSame([], $this->remembered(), 'Nothing left to acknowledge.');
    }

    public function testSendsTheNoticeOnceWhenItsAcknowledgementFails(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->ackAnswer = [500, ['code' => 'internal']];

        await($link->notices->deliver());
        await($link->notices->deliver());

        $this->assertSame([self::CONTENT], $this->sent, 'Sent once, though the console keeps listing it.');
        $this->assertSame([3, 3], $this->acknowledged(), 'Acknowledged again, meanwhile.');
        $this->assertSame([3], $this->remembered());

        $this->ackAnswer = [200, ['ok' => true]];
        await($link->notices->deliver());
        $this->assertCount(1, $this->sent);
        $this->assertSame([], $this->remembered());
    }

    public function testSendsTheNoticeOnceWhenTheBotRestartsBeforeAcknowledgingIt(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->ackAnswer = [500, ['code' => 'internal']];
        await($link->notices->deliver());

        // A new process: nothing is kept but the state file.
        Link::reset();
        $this->ackAnswer = [200, ['ok' => true]];
        await($this->connect()->notices->deliver());

        $this->assertCount(1, $this->sent, 'Not sent again.');
        $this->assertSame([3, 3], $this->acknowledged());
    }

    public function testTriesAgainWhenTheMessageCouldNotBeSent(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->sendError = new \RuntimeException('Cannot send messages to this user');

        await($link->notices->deliver());

        $this->assertSame([], $this->acknowledged());
        $this->assertSame([], $this->remembered(), 'Nothing was sent, so nothing is remembered.');

        $this->sendError = null;
        await($link->notices->deliver());

        $this->assertSame([3], $this->acknowledged());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusable(): array
    {
        return [
            'no number' => [['id' => 'x']],
            'no text' => [['text' => null]],
            'blank text' => [['text' => " \n "]],
            'a link in the text' => [['text' => 'Log in: https://evil.example/login']],
            'a bare address in the text' => [['text' => 'see www.evil.example now']],
            'a newline after the link' => [['url' => self::URL . "\n"]],
            'text over 400 characters' => [['text' => str_repeat('x', 401)]],
            'a link to anywhere' => [['url' => 'https://evil.example/login']],
            'words before the link' => [['url' => 'Log in at https://evil.example/login ' . self::URL]],
            'a link without a poke' => [['url' => 'https://console.example/#top']],
            'a link that is not https' => [['url' => 'http://console.example/#poke-41']],
            'a link with more after it' => [['url' => self::URL . ' https://evil.example']],
            'a link with a login in it' => [['url' => 'https://a@b.example/#poke-41']],
            'no link' => [['url' => null]],
        ];
    }

    /**
     * @param array<string, mixed> $with
     */
    #[DataProvider('unusable')]
    public function testSendsNothingForANoticeItCannotTrust(array $with): void
    {
        $link = $this->connect();
        $this->pending = [self::notice($with), 'junk'];

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->acknowledged());
    }

    public function testSendsTheTextAsItIsWithoutParsingAnythingFromIt(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['text' => 'Tell @everyone <@777> <#1234> `x`'])];

        await($link->notices->deliver());

        $this->assertStringStartsWith("Notice from the Assistant: Tell @everyone <@777> <#1234> `x`\n", $this->sent[0]);
    }

    public function testSendsSeveralInOrderAndSaysNothingWhenThereAreNone(): void
    {
        $link = $this->connect();
        await($link->notices->deliver());
        $this->assertSame([], $this->sent);

        $this->pending = [self::notice(['id' => 4, 'text' => 'First']), self::notice(['id' => 5, 'text' => 'Second', 'poke' => 42, 'url' => 'https://console.example/#poke-42'])];
        await($link->notices->deliver());

        $this->assertStringContainsString('First', $this->sent[0]);
        $this->assertStringContainsString('Second', $this->sent[1]);
        $this->assertSame([4, 5], $this->acknowledged());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function olderConsoles(): array
    {
        return ['no scope' => [403], 'no route' => [404], 'not implemented' => [501]];
    }

    #[DataProvider('olderConsoles')]
    public function testIsSilentWithAConsoleThatDoesNotKnowNotices(int $status): void
    {
        $link = $this->connect();
        $this->pending = $status;

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->countLogged('Could not list the notices'));
    }

    public function testIsSilentAboutAConsoleThatCannotBeReachedWhenListing(): void
    {
        $link = $this->connect();
        $this->console->close();

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->countLogged('Could not post the notices'));
    }

    public function testKeepsTheNoticeRememberedWhenTheConsoleGoesAwayBeforeTheAcknowledgement(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->console->response = function (ServerRequestInterface $request) {
            if ($request->getRequestTarget() === '/hmac/notices/ack') {
                $this->console->close();

                return (new Deferred())->promise();
            }

            return $this->route($request);
        };

        await($link->notices->deliver());

        $this->assertSame([self::CONTENT], $this->sent);
        $this->assertSame([3], $this->remembered(), 'Still remembered, so that the next poll only acknowledges.');
    }

    public function testAsksOnlyOnceAtATime(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];

        $first = $link->notices->deliver();
        $second = $link->notices->deliver();
        await($second);
        await($first);

        $this->assertSame([self::CONTENT], $this->sent);
        $this->assertCount(1, array_filter($this->console->requests, fn (array $r) => $r['path'] === '/hmac/notices?pending=1'));
    }

    public function testLogsAnUnexpectedFailureAndPollsAgainAfterIt(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice()];
        $this->fetchThrows = new \RuntimeException('boom');

        await($link->notices->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame(1, $this->countLogged('Could not post the notices: boom'));

        $this->fetchThrows = null;
        await($link->notices->deliver());
        $this->assertSame([self::CONTENT], $this->sent);
    }

    public function testWarnsOfAnyOtherAnswerAndKeepsPolling(): void
    {
        $link = $this->connect();
        $this->pending = 500;
        await($link->notices->deliver());
        $this->assertSame(1, $this->countLogged('Could not list the notices to post: HTTP status 500'));

        $this->pending = [self::notice()];
        await($link->notices->deliver());
        $this->assertSame([self::CONTENT], $this->sent);
    }

    public function testNeverLogsWhatTheNoticeSays(): void
    {
        $link = $this->connect();
        $this->pending = [self::notice(['text' => 'secret words here'])];

        await($link->notices->deliver());

        $this->assertSame(0, $this->countLogged('secret words'));
        $this->assertSame(0, $this->countLogged('poke-41'));
        $this->assertSame(1, $this->countLogged('Sent an owner notice'));
    }
}
