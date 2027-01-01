<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Assistant\Todo;
use App\Commands\Global\TodoCommand;
use App\Console\Link;
use Discord\Parts\Channel\Channel;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use Tests\Feature\ChatsInDirectMessages;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;
use function React\Promise\reject;

/**
 * `/todo` adds a request through the bot console, and the status changes of the requests are posted where they were asked.
 */
final class TodoCommandTest extends CommandTestCase
{
    use ChatsInDirectMessages;

    private const string ADDED = 'Added R-12. Not started: an agent picks it up by hand.';

    private FakeConsole $console;

    private string $stateFile;

    /** Where the console's changes are now. */
    private int $latest = 40;

    /** @var array<string, mixed> What the console says its settings are. */
    private array $settings;

    /** @var array{0: int, 1: array<string, mixed>} What the console answers to a new request. */
    private array $addAnswer = [200, ['ok' => true, 'public_id' => 'R-12']];

    /** @var array{0: int, 1: array<string, mixed>} What it answers when asked for the status changes. */
    private array $changesAnswer = [200, ['cursor' => 0, 'changes' => []]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, "a-key\n");
        $this->stateFile = "{$this->recordings}/state/console.json";
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => $this->stateFile]);
        $this->settings = self::settings();
    }

    protected function tearDown(): void
    {
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    private static function settings(array $scopes = ['relay', 'todo'], string $id = '555'): array
    {
        return [
            'version' => 1,
            'config' => ['dm_relay' => true],
            'allowlist' => [['discord_id' => $id, 'role' => 'sky', 'scopes' => $scopes]],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();

        return match (true) {
            str_starts_with($target, '/hmac/config') => self::json(200, $this->settings),
            $target === '/hmac/requests' => self::json(...$this->addAnswer),
            $target === '/hmac/requests?since=latest' => self::json(200, ['cursor' => $this->latest, 'changes' => []]),
            str_starts_with($target, '/hmac/requests?since=') => self::json($this->changesAnswer[0], $this->since($target, $this->changesAnswer[1])),
            default => self::json(404, ['code' => 'no_route']),
        };
    }

    /**
     * What the console says of the changes after a cursor: none once it is at the end.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function since(string $target, array $body): array
    {
        $since = (int) substr($target, strlen('/hmac/requests?since='));

        return isset($body['cursor']) && $since >= $body['cursor'] ? [...$body, 'changes' => []] : $body;
    }

    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link);
        await($link->settings->refresh());

        return $link;
    }

    /**
     * @param array<string, string> $choices
     */
    private function todo(array $choices = ['text' => 'Add a thing', 'repo' => 'tracker'], string $userId = '555'): void
    {
        await((new TodoCommand($this->discord))->handle($this->interaction(null, guildId: self::GUILD_ID, userId: $userId, choices: $choices)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function added(): array
    {
        return array_values(array_map(
            fn (array $request) => json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR),
            array_filter($this->console->requests, fn (array $request) => $request['path'] === '/hmac/requests'),
        ));
    }

    /**
     * @return list<string>
     */
    private function asked(): array
    {
        return array_values(array_filter(array_column($this->console->requests, 'path'), fn (string $path) => str_starts_with($path, '/hmac/requests?')));
    }

    public function testAddsARequestAndSaysItIsNotStarted(): void
    {
        $this->connect();
        $this->interactionChannelId = '777';

        $this->todo();

        $this->assertTrue($this->acknowledged, 'Deferred: the console is a call away and Discord waits three seconds.');
        $this->assertSame([], $this->responses);
        $this->assertSame([self::ADDED], $this->updates);
        $this->assertSame([[
            'discord_message_id' => self::INTERACTION_ID,
            'author_id' => '555',
            'source' => 'slash',
            'text' => 'Add a thing',
            'channel_id' => '777',
            'repo' => 'tracker',
        ]], $this->added());
        $this->assertSame([], $this->loggedProblems());
    }

    public function testTheRepoIsOptionalAndOnlyAKnownOneIsSent(): void
    {
        $this->connect();

        $this->todo(['text' => 'Add a thing']);
        $this->todo(['text' => 'Add another', 'repo' => 'somewhere-else']);

        $this->assertArrayNotHasKey('repo', $this->added()[0]);
        $this->assertArrayNotHasKey('channel_id', $this->added()[0], 'Not asked in a channel the bot knows.');
        $this->assertArrayNotHasKey('repo', $this->added()[1]);
    }

    public function testSaysNotAvailableToWhoCannot(): void
    {
        $this->settings = self::settings(scopes: ['relay']);
        $this->connect();

        $this->todo();

        $this->assertFalse($this->acknowledged);
        $this->assertSame([['content' => Todo::NOT_AVAILABLE, 'ephemeral' => true]], $this->responses);
        $this->assertSame([], $this->added());
    }

    public function testSaysNotAvailableToSomeoneNotOnTheAllowlist(): void
    {
        $this->connect();

        $this->todo(userId: '666');

        $this->assertSame([['content' => Todo::NOT_AVAILABLE, 'ephemeral' => true]], $this->responses);
        $this->assertSame([], $this->added());
    }

    public function testSaysNotAvailableUntilTheSettingsArrive(): void
    {
        $this->todo();

        $this->assertSame([['content' => Todo::NOT_AVAILABLE, 'ephemeral' => true]], $this->responses);
        $this->assertSame([], $this->added());
    }

    public function testSaysNotAvailableWithoutAConsole(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '']);

        $this->todo();

        $this->assertSame([['content' => Todo::NOT_AVAILABLE, 'ephemeral' => true]], $this->responses);
    }

    public function testTheConsoleHasTheLastWordOnWhoMayAsk(): void
    {
        $this->connect();
        $this->addAnswer = [403, ['code' => 'not_allowed', 'error' => 'Secret: not allowed']];

        $this->todo();

        $this->assertSame([Todo::NOT_AVAILABLE], $this->updates);
    }

    /**
     * @return array<string, array{int, array<string, mixed>, string}>
     */
    public static function refusals(): array
    {
        return [
            'cap' => [429, ['code' => 'cap'], 'Too many requests today, try again tomorrow. Nothing was added.'],
            'paused' => [503, ['code' => 'paused'], 'Paused by Sky. Nothing was added.'],
            'bad request' => [400, ['code' => 'bad_request'], 'The console refused that request. Nothing was added.'],
            'an error' => [500, ['code' => 'internal'], 'The console failed on that request. Nothing was added.'],
            'no id in the answer' => [200, ['ok' => true], 'The console failed on that request. Nothing was added.'],
            'an id that is not one' => [200, ['public_id' => '<@123> everyone'], 'The console failed on that request. Nothing was added.'],
            '503 that is not a pause' => [503, ['code' => 'busy'], 'The console failed on that request. Nothing was added.'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testSaysSoWhenTheConsoleRefuses(int $status, array $body, string $text): void
    {
        $this->connect();
        $this->addAnswer = [$status, $body];

        $this->todo();

        $this->assertSame([$text], $this->updates, 'A text of the bot\'s own, never the console\'s words.');
    }

    public function testSaysSoWhenTheConsoleCannotBeReachedAfterAskingTwice(): void
    {
        $this->connect();
        $this->console->close();

        $this->todo();

        $this->assertSame(['The console is not reachable. Nothing was added.'], $this->updates);
        $this->assertCount(1, $this->loggedProblems(), 'Logged once, though it was asked twice.');
    }

    public function testRefusesARequestTheConsoleWouldRefuseForItsLength(): void
    {
        $this->connect();

        $this->todo(['text' => str_repeat('a', 2001)]);
        $this->todo(['text' => '   ']);
        $this->todo([]);

        $this->assertSame(array_fill(0, 3, 'A request needs between 1 and 2000 characters. Nothing was added.'), $this->updates);
        $this->assertSame([], $this->added());
    }

    public function testNoMentionsInTheReply(): void
    {
        $this->connect();
        $this->addAnswer = [200, ['public_id' => 'R-12', 'echo' => '@everyone']];

        $this->todo(['text' => 'hello @everyone <@777>']);

        $this->assertSame('hello @everyone <@777>', $this->added()[0]['text']);
        $this->assertSame([self::ADDED], $this->updates);
    }

    public function testTheFirstPollMovesTheCursorToWhereTheConsoleIsAndAsksAgainLaterIfItCannot(): void
    {
        $link = $this->connect();
        $this->console->response = fn () => self::json(500, ['code' => 'internal']);

        await($link->todo->poll());

        $this->assertFileDoesNotExist($this->stateFile);
        $this->assertStringContainsString('HTTP status 500', $this->loggedProblems()[0]);
    }

    public function testSaysSoWhenTheRequestIsOverTodaysLimit(): void
    {
        $this->connect();
        $this->addAnswer = [200, ['public_id' => 'R-12', 'over_cap' => true]];

        $this->todo();

        $this->assertSame(["Added R-12. Over today's limit: it waits for tomorrow."], $this->updates);
    }

    public function testTheFirstPollOnlyMovesTheCursorOn(): void
    {
        $link = $this->connect();

        await($link->todo->poll());

        $this->assertSame([], $this->sent, 'The bot starts from now: what changed before it was here is not news.');
        $this->assertSame(['/hmac/requests?since=latest'], $this->asked());
        $this->assertSame(40, json_decode(file_get_contents($this->stateFile), true)['cursor']);
        $this->assertSame(0o600, fileperms($this->stateFile) & 0o777);
    }

    public function testPostsAStatusChangeInTheDmWhereItWasAskedWithItsPullRequest(): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [200, ['cursor' => 42, 'changes' => [
            ['event_id' => 41, 'public_id' => 'R-7', 'status' => 'running', 'author_id' => '555', 'channel_id' => null],
            ['event_id' => 42, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555', 'pr_url' => 'https://github.com/Datanana-com/tracker/pull/9'],
        ]]];

        await($link->todo->poll());

        $this->assertSame(['R-7 is being worked on.', 'R-7 is done. PR: https://github.com/Datanana-com/tracker/pull/9'], $this->sent);
        $this->assertSame(42, json_decode(file_get_contents($this->stateFile), true)['cursor']);
        $this->assertSame(['/hmac/requests?since=5', '/hmac/requests?since=42'], $this->asked());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function changes(): array
    {
        return [
            'a request still open is not news' => [['status' => 'open'], ''],
            'a status it does not know' => [['status' => 'new-status'], ''],
            'no link for a request waiting on Sky' => [['status' => 'waiting-sky', 'pr_url' => 'https://github.com/Datanana-com/tracker/pull/9'], 'R-7 is waiting on Sky on the DTD.'],
            'a link that is not a pull request' => [['status' => 'failed', 'pr_url' => 'https://evil.example/pull/1'], 'R-7 failed.'],
            'a pull request link with more in it' => [['status' => 'done', 'pr_url' => 'https://github.com/a/b/pull/1 @everyone'], 'R-7 is done.'],
            'rejected' => [['status' => 'rejected'], 'R-7 was rejected.'],
            'needs clarification' => [['status' => 'clarify'], 'R-7 needs clarification.'],
        ];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function testSaysOnlyWhatIsKnownOfAStatusChange(array $change, string $text): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => [['event_id' => 41, 'public_id' => 'R-7', 'author_id' => '555', ...$change]]]];

        await($link->todo->poll());

        $this->assertSame($text === '' ? [] : [$text], $this->sent);
        $this->assertSame(41, json_decode(file_get_contents($this->stateFile), true)['cursor'], 'Moved past it, posted or not.');
    }

    public function testSkipsWhatIsMalformed(): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [200, ['cursor' => 44, 'changes' => [
            'junk',
            ['event_id' => 'x', 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555'],
            ['event_id' => 43, 'public_id' => 'not-an-id', 'status' => 'done', 'author_id' => '555'],
            ['event_id' => 44, 'public_id' => 'R-7', 'status' => 'done'],
        ]]];

        await($link->todo->poll());

        $this->assertSame([], $this->sent, 'Nowhere to say it: no channel and no one to DM.');
        $this->assertStringContainsString('Could not tell where R-7 was asked.', $this->loggedProblems()[0]);
    }

    public function testPostsInTheChannelWhereItWasAskedWhenTheBotKnowsIt(): void
    {
        $link = $this->startedPolling();
        $this->knownChannels['777'] = $this->dm('the-channel');
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => [['event_id' => 41, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555', 'channel_id' => '777']]]];

        await($link->todo->poll());

        $this->assertSame(['R-7 is done.'], $this->sent);
        $this->assertSame(['sent the-channel'], $this->events, 'In the channel, not in a DM.');
    }

    public function testDoesNotPostInAChannelOfAServerTheBotDoesNotWorkIn(): void
    {
        $this->setEnv(['ALLOWED_GUILDS' => '100', 'READ_ONLY_GUILDS' => '200']);
        $link = $this->startedPolling();
        $channel = $this->dm('the-channel');
        $channel->guild_id = '200';
        $this->knownChannels['777'] = $channel;
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => [['event_id' => 41, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555', 'channel_id' => '777']]]];

        await($link->todo->poll());

        $this->assertSame(['sent 555'], $this->events, 'In the DM of the person who asked, not in the server.');
    }

    public function testFallsBackToTheDmWhenTheChannelCannotBePostedIn(): void
    {
        $link = $this->startedPolling();
        $blocked = static::getStubBuilder(Channel::class)->disableOriginalConstructor()->onlyMethods(['sendMessage'])->getStub();
        $blocked->method('sendMessage')->willReturn(reject(new \RuntimeException('Missing Permissions')));
        $this->knownChannels['777'] = $blocked;
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => [['event_id' => 41, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555', 'channel_id' => '777']]]];

        await($link->todo->poll());

        $this->assertSame(['R-7 is done.'], $this->sent);
        $this->assertSame(['sent 555'], $this->events, 'In the DM of the person who asked.');
        $this->assertSame(41, json_decode(file_get_contents($this->stateFile), true)['cursor']);
        $this->assertSame([], $this->loggedProblems());
    }

    public function testGivesUpOnAChangeThatCannotBePostedAnywhereAndGoesOn(): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [200, ['cursor' => 42, 'changes' => [
            ['event_id' => 41, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555'],
            ['event_id' => 42, 'public_id' => 'R-8', 'status' => 'done', 'author_id' => '666'],
        ]]];
        $this->sendError = new \RuntimeException('Cannot send messages to this user: secret');

        await($link->todo->poll());

        $this->assertSame(42, json_decode(file_get_contents($this->stateFile), true)['cursor'], 'Moved past both: one change does not block the others.');
        $this->assertCount(2, $this->loggedProblems());
        $this->assertStringContainsString('Could not post the status of R-7', $this->loggedProblems()[0]);
        $this->assertStringContainsString('Could not post the status of R-8', $this->loggedProblems()[1]);
        $this->assertStringNotContainsString('secret', implode($this->loggedProblems()), 'Ids only.');

        $this->sendError = null;
        $this->changesAnswer = [200, ['cursor' => 43, 'changes' => [['event_id' => 43, 'public_id' => 'R-9', 'status' => 'done', 'author_id' => '555']]]];
        await($link->todo->poll());

        $this->assertSame(['R-9 is done.'], array_slice($this->sent, -1));
        $this->assertSame(43, json_decode(file_get_contents($this->stateFile), true)['cursor']);
    }

    public function testDoesNotReadTheChangesAgainAfterARestart(): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => [['event_id' => 41, 'public_id' => 'R-7', 'status' => 'done', 'author_id' => '555']]]];
        await($link->todo->poll());

        Link::reset();
        $this->changesAnswer = [200, ['cursor' => 41, 'changes' => []]];
        await($this->connect()->todo->poll());

        $this->assertSame(['R-7 is done.'], $this->sent);
        $this->assertSame('/hmac/requests?since=41', $this->asked()[array_key_last($this->asked())]);
    }

    public function testKeepsTheCursorWhenTheConsoleAnswersBadly(): void
    {
        $link = $this->startedPolling();
        $this->changesAnswer = [500, ['code' => 'internal']];

        await($link->todo->poll());

        $this->assertSame(5, json_decode(file_get_contents($this->stateFile), true)['cursor']);
        $this->assertStringContainsString('HTTP status 500', $this->loggedProblems()[0]);
    }

    public function testKeepsTheCursorWhenTheConsoleCannotBeReached(): void
    {
        $link = $this->startedPolling();
        $this->console->close();

        await($link->todo->poll());

        $this->assertSame(5, json_decode(file_get_contents($this->stateFile), true)['cursor']);
        $this->assertCount(1, $this->loggedProblems(), 'The client says once that the console is down.');
    }

    public function testOnePollAtATime(): void
    {
        $link = $this->startedPolling();
        $first = $link->todo->poll();
        await($link->todo->poll());
        await($first);

        $this->assertCount(1, $this->asked(), 'The second poll asked nothing while the first was out.');
    }

    /**
     * The link, with the cursor already at 5: the first poll is over.
     */
    private function startedPolling(): Link
    {
        $link = $this->connect();
        $this->latest = 5;
        await($link->todo->poll());
        $this->console->requests = [];
        $this->changesAnswer = [200, ['cursor' => 5, 'changes' => []]];

        return $link;
    }

    public function testSaysSoWhenTheRequestCannotBeEncodedForTheConsole(): void
    {
        $this->connect();

        $this->todo(['text' => "broken \xB1\x31 text"]);

        $this->assertSame(['The console failed on that request. Nothing was added.'], $this->updates);
        $this->assertSame([], $this->added());
        $this->assertSame(['The request could not be encoded.'], array_map(fn ($line) => substr($line, strlen('Could not add a request: ')), $this->loggedProblems()));
    }
}
