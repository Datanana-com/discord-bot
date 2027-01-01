<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Assistant\DirectChat;
use App\Console\Link;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;

/**
 * Someone with the scope `todo` who asks for something to be done, in a DM, has it put on the to-do list, through the
 * same path as /todo. A question never does, and neither does anyone without the scope. The console is a fake web server,
 * Claude Code a fake program that prints what the test says.
 */
final class DirectTodoTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    private const string KEY = 'todo-test-key';

    private const string ASK = 'please make the open screen show the buddy pack';

    private FakeConsole $console;

    /** @var list<string> The scopes of person 555 on the console's allowlist. */
    private array $scopes = ['todo'];

    private string $role = 'collaborator';

    /** What the console answers to POST /hmac/requests. */
    private int $requestsStatus = 200;

    private int $requestsFiled = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, self::KEY . "\n");
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => "{$this->recordings}/state/console.json"]);
    }

    protected function tearDown(): void
    {
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    private function route(ServerRequestInterface $request): Response
    {
        $target = $request->getRequestTarget();
        $json = fn (int $status, array $body) => new Response($status, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));

        return match (true) {
            str_starts_with($target, '/hmac/config') => $json(200, ['version' => 1, 'config' => ['dm_relay' => false], 'allowlist' => [['discord_id' => '555', 'label' => 'Spartan', 'role' => $this->role, 'scopes' => $this->scopes]]]),
            $target === '/hmac/requests' => $this->requestsStatus === 200 ? $json(200, ['public_id' => 'R-' . (6 + ++$this->requestsFiled), 'over_cap' => false]) : $json($this->requestsStatus, ['error' => 'no', 'code' => 'failed']),
            $target === '/hmac/dm-events' => new Response(204),
            default => $json(404, ['error' => 'no route', 'code' => 'no_route']),
        };
    }

    private function connect(): void
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());
    }

    /**
     * @return list<array<string, mixed>> What was posted to /hmac/requests, decoded.
     */
    private function filed(): array
    {
        $posts = array_filter($this->console->requests, fn (array $request) => $request['path'] === '/hmac/requests' && $request['method'] === 'POST');

        return array_values(array_map(fn (array $request) => json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR), $posts));
    }

    /**
     * Claude answers with this, and the person writes: the answer is the next message sent in the DM.
     */
    private function askFor(string $answer, string $asked = self::ASK): string
    {
        $this->setProcessEnv(['FAKE_CLAUDE_OUTPUT' => $this->claudeSays($answer)]);
        $before = count($this->sent);
        $this->write($asked);
        $this->waitUntil(fn () => count($this->sent) > $before, 'the answer');

        return $this->sent[count($this->sent) - 1];
    }

    public function testFilesWhatAPersonWithTheScopeAsksFor(): void
    {
        $this->connect();

        $told = $this->askFor("Sure, I'll put it on the list.\nADD TO-DO: Make the open screen show the buddy pack.");

        $this->assertSame("Sure, I'll put it on the list.\n\nAdded R-7. Not started: an agent picks it up by hand.", $told);
        $this->assertStringNotContainsString('ADD TO-DO', $told);

        // The same request as /todo's: the person's ID, this message's ID, and where it came from.
        $filed = $this->filed();
        $this->assertCount(1, $filed);
        $this->assertSame('Make the open screen show the buddy pack.', $filed[0]['text']);
        $this->assertSame('555', $filed[0]['author_id']);
        $this->assertSame('dm', $filed[0]['source']);
        $this->assertSame('dm-555', $filed[0]['channel_id']);
        $this->assertMatchesRegularExpression('/^\d{19}$/', $filed[0]['discord_message_id']);
        $this->assertArrayNotHasKey('repo', $filed[0]);

        // Claude is told how, and told that questions never do.
        $system = $this->lastSystemPrompt();
        $this->assertStringContainsString('ADD TO-DO:', $system);
        $this->assertStringContainsString('how much work is left', $system);

        // The log has the length and no words.
        $logged = $this->logged('Filed a request from a DM');
        $this->assertCount(1, $logged);
        $this->assertSame(['user', 'characters'], array_keys($logged[0]));
        $this->assertLogsNeverMention('buddy pack', 'open screen');
        $this->assertSame([], $this->loggedProblems());
    }

    public function testARequestThatNeedsSkyIsSaidToBeReviewedFirst(): void
    {
        $this->connect();

        $told = $this->askFor("Sure.
ADD TO-DO: [review] Raise the pack price to double and add a new trading feature.");

        $this->assertSame("Sure.

Added R-7. Sky reviews it first.", $told);
        $filed = $this->filed();
        $this->assertSame('Raise the pack price to double and add a new trading feature.', $filed[0]['text'], 'The mark is not part of the request.');
        $this->assertSame('feature', $filed[0]['kind']);

        // A fix or a small task goes as it did: no kind, no review.
        $this->assertSame("Sure.

Added R-8. Not started: an agent picks it up by hand.", $this->askFor("Sure.
ADD TO-DO: Fix the pack label."));
        $this->assertArrayNotHasKey('kind', $this->filed()[1]);
    }

    public function testSkyHimselfIsNotToldHisRequestsWaitForHim(): void
    {
        $this->role = 'sky';
        $this->setEnv(['SKY_DISCORD_ID' => '555']);
        $this->connect();

        $this->assertSame("Sure.

Added R-7. Not started: an agent picks it up by hand.", $this->askFor("Sure.
ADD TO-DO: [review] Add a new pack type."));
        $this->assertArrayNotHasKey('kind', $this->filed()[0]);
    }

    public function testAQuestionFilesNothing(): void
    {
        $this->connect();

        $told = $this->askFor('About two weeks of testing are left.', 'how much work left for the buddy update to go live');

        $this->assertSame('About two weeks of testing are left.', $told);
        $this->assertSame([], $this->filed());
        $this->assertSame([], $this->logged('Filed a request from a DM'));
    }

    public function testALineLikeTheMarkerThatEndsNothingFilesNothing(): void
    {
        $this->connect();

        // In the middle of an answer, it is words like any other.
        $told = $this->askFor("ADD TO-DO: not a request, a quote.\nThat is what the list line looks like.");
        $this->assertSame("ADD TO-DO: not a request, a quote.\nThat is what the list line looks like.", $told);

        // With no request on it, it files nothing and is not shown.
        $told = $this->askFor("Done.\nADD TO-DO:   ");
        $this->assertSame('Done.', $told);

        $this->assertSame([], $this->filed());
    }

    public function testNobodyWithoutTheScopeFilesAnything(): void
    {
        $this->scopes = ['relay', 'voice'];
        $this->connect();

        // Claude was not told about the list, and writes the line anyway.
        $told = $this->askFor("I'll note that.\nADD TO-DO: Make the open screen show the buddy pack.");

        $this->assertSame("I'll note that.", $told);
        $this->assertSame([], $this->filed());
        $this->assertStringNotContainsString('ADD TO-DO', $this->lastSystemPrompt(), 'Nothing says it exists.');
        $this->assertStringNotContainsString('to-do', strtolower($this->lastPrompt()));

        // With nothing else to say, they are told what /todo tells them.
        $this->assertSame('Not available.', $this->askFor('ADD TO-DO: Make the open screen show the buddy pack.'));
        $this->assertSame([], $this->filed());
        $this->assertCount(2, $this->logged('Dropped a request: no scope'));
        $this->assertSame([], $this->loggedProblems());
    }

    public function testNobodyIsAllowedBeforeTheBotHasTheConsolesSettingsOrWithoutAConsole(): void
    {
        // Only Sky is answered that early.
        $this->setEnv(['SKY_DISCORD_ID' => '555']);

        $told = $this->askFor("Noted.\nADD TO-DO: Make the open screen show the buddy pack.");

        $this->assertSame('Noted.', $told);
        $this->assertSame([], $this->filed());
        $this->assertStringNotContainsString('ADD TO-DO', $this->lastSystemPrompt());

        $this->setEnv(['BOT_CONSOLE_URL' => '', 'BOT_CONSOLE_KEY_FILE' => '']);
        Link::reset();

        $this->assertSame('Noted.', $this->askFor("Noted.\nADD TO-DO: Make the open screen show the buddy pack."));
        $this->assertSame([], $this->filed());
    }

    public function testTheSameRequestIsFiledOncePerChat(): void
    {
        $this->connect();
        $this->askFor("On it.\nADD TO-DO: Make the open screen show the buddy pack.");

        // Asked again, in other words and spaces: the same request.
        $told = $this->askFor("On it.\nADD TO-DO:  make the OPEN screen   show the buddy pack. ");

        $this->assertSame("On it.\n\nAlready on the list as R-7.", $told);
        $this->assertCount(1, $this->filed());
        $this->assertCount(1, $this->logged('Dropped a request: filed before'));

        // Another request is another one.
        $this->assertStringContainsString('Added R-8.', $this->askFor("On it.\nADD TO-DO: Fix the pack price label."));
        $this->assertCount(2, $this->filed());
    }

    public function testARequestThatFailedCanBeAskedAgain(): void
    {
        $this->connect();
        $this->requestsStatus = 503;

        $this->assertSame("On it.\n\nThe console failed on that request. Nothing was added.", $this->askFor("On it.\nADD TO-DO: Make the open screen show the buddy pack."));
        $this->assertSame([], $this->logged('Filed a request from a DM'));

        $this->requestsStatus = 200;
        $this->assertStringContainsString('Added R-7.', $this->askFor("On it.\nADD TO-DO: Make the open screen show the buddy pack."));
        $this->assertCount(2, $this->filed());
    }

    public function testNothingIsFiledForSomethingAskedBeforeForget(): void
    {
        $this->connect();
        touch($this->claudeResume);
        unlink($this->claudeResume);
        $this->setProcessEnv(['FAKE_CLAUDE_OUTPUT' => $this->claudeSays("On it.\nADD TO-DO: Make the open screen show the buddy pack."), 'FAKE_CLAUDE_PAUSE' => '5']);
        $this->write(self::ASK);
        $this->waitUntil(fn () => is_file($this->claudeLog), 'Claude to be asked');

        DirectChat::forget('555');
        touch($this->claudeResume);

        $this->waitUntil(fn () => $this->sent !== [], 'the answer');
        $this->assertSame(['On it.'], $this->sent);
        $this->assertSame([], $this->filed());
        $this->assertCount(1, $this->logged('Dropped a request: forgotten'));
    }
}
