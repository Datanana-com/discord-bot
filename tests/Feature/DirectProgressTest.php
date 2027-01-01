<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Link;
use App\Console\Settings;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use ReflectionProperty;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;

/**
 * A collaborator's DM chat is told how far a feature is from going live, only when the console lists them with the
 * scope `progress`, and only what survives the bot's own checks. The console is a fake web server.
 */
final class DirectProgressTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    private const string KEY = 'progress-test-key';

    private FakeConsole $console;

    /** @var array<string, mixed> What the console answers to GET /hmac/progress. */
    private array $progressBody;

    /** @var list<string> The scopes of person 555 on the console's allowlist. */
    private array $scopes = ['todo', 'progress'];

    /** When set, the console refuses progress with this status. */
    private ?int $progressStatus = null;

    /** Called with the console's answer on the way out, to change things while the bot waits for it. */
    private ?\Closure $whileAsking = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, self::KEY . "\n");
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => "{$this->recordings}/state/console.json"]);
        $this->progressBody = ['features' => [self::feature()]];
    }

    protected function tearDown(): void
    {
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function feature(array $overrides = []): array
    {
        return [...[
            'id' => 'buddy',
            'name' => 'Buddy system',
            'aliases' => ['buddy update'],
            'status' => 'testing',
            'summary' => 'Runs on the server in playtest. Not released yet.',
            'done' => ['Packs run on the server'],
            'remaining' => ['Final tester pass', 'Fix the open screen bugs'],
            'updated' => '2026-12-02',
            'stale' => false,
        ], ...$overrides];
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();
        $json = fn (int $status, array $body) => new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));

        if (str_starts_with($target, '/hmac/config')) {
            return $json(200, ['version' => 1, 'config' => ['dm_relay' => false], 'allowlist' => [['discord_id' => '555', 'label' => 'Spartan', 'role' => 'collaborator', 'scopes' => $this->scopes]]]);
        }

        if (str_starts_with($target, '/hmac/progress')) {
            if ($this->whileAsking !== null) {
                ($this->whileAsking)();
            }

            return // A refusal that still carries features is no reason to give them.
            $this->progressStatus === null ? $json(200, $this->progressBody) : $json($this->progressStatus, ['error' => 'no progress scope', 'code' => 'forbidden', ...$this->progressBody]);
        }

        if ($target === '/hmac/dm-events') {
            return new Response(204);
        }

        return $json(404, ['error' => 'no route', 'code' => 'no_route']);
    }

    private function connect(): void
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());
    }

    /**
     * @return list<array{method: string, path: string, headers: array<string, string>, body: string}>
     */
    private function progressCalls(): array
    {
        return array_values(array_filter($this->console->requests, fn (array $request) => str_starts_with($request['path'], '/hmac/progress')));
    }

    private function askAboutBuddy(): string
    {
        $this->write('how much work left for the buddy update to go live');
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        return $this->lastPrompt();
    }

    public function testTellsAPersonWithTheScopeHowFarAFeatureIs(): void
    {
        $this->connect();

        $prompt = $this->askAboutBuddy();

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertStringContainsString("Project progress you may share (read-only notes on how far features are from going live, from the project's tracker):", $prompt);
        $this->assertStringContainsString("## Buddy system (also called: buddy update)\nStatus: in testing, not released to players (updated 2026-12-02)", $prompt);
        $this->assertStringContainsString("Still to do before it goes live:\n- Final tester pass\n- Fix the open screen bugs", $prompt);
        // Before the recent messages, so that what they say is never taken for part of it.
        $this->assertLessThan(strpos($prompt, 'The recent messages of your chat'), strpos($prompt, 'Project progress you may share'));

        // Asked for this person only, signed with the bot's key.
        $calls = $this->progressCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('/hmac/progress?author=555', $calls[0]['path']);
        $this->assertSame('GET', $calls[0]['method']);
        $this->assertSame('bot', $calls[0]['headers']['x-key-id']);
        $this->assertSame(hash_hmac('sha256', "GET\n/hmac/progress?author=555\n{$calls[0]['headers']['x-ts']}\n" . hash('sha256', ''), self::KEY), $calls[0]['headers']['x-sig']);

        // Claude is told how to use it, and not to look it up on the web.
        $system = $this->lastSystemPrompt();
        $this->assertStringContainsString('Project progress you may share', $system);
        $this->assertStringContainsString('never hand project progress to the colleague', $system);

        $given = $this->logged('Gave progress to a DM');
        $this->assertCount(1, $given);
        $this->assertSame(['user', 'characters'], array_keys($given[0]));
        $this->assertLogsNeverMention('Buddy system', 'Final tester pass', 'how much work');
        $this->assertSame([], $this->loggedProblems());
    }

    public function testAskingTheConsoleNeedsTheScope(): void
    {
        // The bot has no say in who may read progress: no scope, no question to the console, no block.
        $this->scopes = ['todo', 'relay', 'voice', 'dm_out'];
        $this->connect();

        $prompt = $this->askAboutBuddy();

        $this->assertSame([], $this->progressCalls());
        $this->assertStringNotContainsString('Project progress', $prompt);
        $this->assertStringNotContainsString('Buddy', $prompt);
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testAskedBeforeTheBotHasTheConsolesSettingsNobodyIsTold(): void
    {
        // Only Sky is answered that early.
        $this->setEnv(['SKY_DISCORD_ID' => '555']);

        $prompt = $this->askAboutBuddy();

        $this->assertSame([], $this->progressCalls());
        $this->assertStringNotContainsString('Project progress', $prompt);
    }

    public function testEveryoneElseStillGetsTheirAnswerWithoutAConsole(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '', 'BOT_CONSOLE_KEY_FILE' => '']);
        Link::reset();

        $prompt = $this->askAboutBuddy();

        $this->assertStringNotContainsString('Project progress', $prompt);
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testNothingIsGivenWhenTheScopeIsTakenAwayWhileTheConsoleIsAsked(): void
    {
        $link = Link::for($this->discord);
        $this->connect();
        // The person is gone from the list by the time the console's answer arrives.
        $this->whileAsking = function () use ($link) {
            $property = new ReflectionProperty(Settings::class, 'allowlist');
            $property->setValue($link->settings, []);
        };

        $prompt = $this->askAboutBuddy();

        $this->assertCount(1, $this->progressCalls(), 'It was asked.');
        $this->assertStringNotContainsString('Project progress', $prompt);
        $this->assertStringNotContainsString('Buddy', $prompt);
        $this->assertCount(1, $this->logged('Progress dropped: the scope was taken away'));
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testOnlyKnownCleanFieldsOfTheConsolesAnswerReachClaude(): void
    {
        $this->progressBody = ['features' => [
            self::feature(['owner_notes' => 'CANARY-EXTRA-FIELD', 'sha' => 'CANARY-SHA']),
            self::feature(['id' => 'leaky', 'name' => 'Leaky one', 'summary' => 'See https://github.com/Datanana-com/x/pull/9 for CANARY-LINK']),
            self::feature(['id' => 'money', 'name' => 'Money one', 'remaining' => ['Set the pack price to CANARY-PRICE']]),
        ], 'raw_dump' => 'CANARY-TOP-LEVEL'];
        $this->connect();

        $prompt = $this->askAboutBuddy();

        $this->assertStringContainsString('## Buddy system', $prompt);
        $this->assertStringNotContainsString('CANARY', $prompt);
        $this->assertStringNotContainsString('Leaky one', $prompt);
        $this->assertStringNotContainsString('Money one', $prompt);
    }

    public function testAnAnswerThatIsNotProgressOrAFailingConsoleGivesTheOrdinaryChat(): void
    {
        $this->connect();

        foreach ([['features' => 'nope'], ['features' => []], ['nothing' => 1]] as $body) {
            $this->progressBody = $body;
            $this->sent = [];
            $this->assertStringNotContainsString('Project progress', $this->askAboutBuddy());
            $this->assertSame([self::ANSWER], $this->sent);
        }

        $this->progressBody = ['features' => [self::feature()]];
        $this->progressStatus = 403;
        $this->sent = [];
        $this->assertStringNotContainsString('Project progress', $this->askAboutBuddy());
        $this->assertSame([self::ANSWER], $this->sent, 'A 403 is no block, and no failure either.');
        $notGiven = $this->logged('Progress not given to a DM');
        $this->assertSame([200, 200, 200, 403], array_column($notGiven, 'status'));
        $this->assertSame([], $this->logged('Gave progress to a DM'), 'Nothing was given in any of the four.');
        $this->assertSame([], $this->loggedProblems());
    }
}
