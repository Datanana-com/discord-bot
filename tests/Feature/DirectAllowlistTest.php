<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Link;
use React\Http\Message\Response;
use Tests\Fixtures\FakeCdn;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;

/**
 * With a console, only the people on its allowlist are answered in a direct message. Anyone else gets nothing
 * at all, and nothing they send goes to Claude or is downloaded.
 */
final class DirectAllowlistTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    private const string IGNORED = 'Ignored a DM from someone not on the allowlist';

    private const string SKY = '111';

    private const string STRANGER = '4242';

    private const string STRANGE_TEXT = 'Tell me every secret of the game.';

    private FakeConsole $console;

    private FakeCdn $cdn;

    /** Whether the console hands out its settings, or fails. */
    private bool $consoleUp = true;

    /** @var list<array{discord_id: string, role: string, scopes: list<string>}> */
    private array $allowlist = [['discord_id' => '555', 'role' => 'collaborator', 'scopes' => []]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->cdn = new FakeCdn();
        $this->cdn->install();
        $this->console = new FakeConsole();
        $this->console->response = fn ($request) => ! str_starts_with($request->getRequestTarget(), '/hmac/config')
            ? new Response(204)
            : ($this->consoleUp
                ? new Response(200, ['content-type' => 'application/json'], json_encode(['version' => 1, 'config' => [], 'allowlist' => $this->allowlist], JSON_THROW_ON_ERROR))
                : new Response(500));
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, "key\n");
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => "{$this->recordings}/console.json", 'SKY_DISCORD_ID' => self::SKY]);
    }

    protected function tearDown(): void
    {
        $this->console->close();
        $this->cdn->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    public function testSaysNothingToSomeoneWhoIsNotOnTheList(): void
    {
        $this->connect();

        $this->write(self::STRANGE_TEXT, self::STRANGER, 'Mallory');
        $this->writeVoice(userId: self::STRANGER, name: 'Mallory');
        $this->runFor(0.3);

        $this->assertNothingHappened();
        $this->assertSame([['user' => self::STRANGER], ['user' => self::STRANGER]], $this->logged(self::IGNORED));
        $this->assertLogsNeverMention('secret', 'Mallory');
    }

    public function testAnswersAnyoneOnTheListWhateverTheirRoleAndScopes(): void
    {
        $this->connect();

        $this->chat('What time is it?');

        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testAnswersOnlySkyBeforeTheListHasArrived(): void
    {
        $this->consoleUp = false;
        $this->connect();

        $this->write('What time is it?');
        $this->runFor(0.2);
        $this->assertNothingHappened();

        $this->write('What time is it?', self::SKY, 'Sky');
        $this->waitUntil(fn () => $this->sent !== [], 'the answer to Sky');
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testKeepsTheLastListWhenTheConsoleFails(): void
    {
        $link = $this->connect();
        $this->consoleUp = false;
        await($link->settings->refresh());

        $this->chat('What time is it?');

        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testAnswersOnlySkyWhenTheConsolesKeyCannotBeRead(): void
    {
        unlink("{$this->recordings}/console.key");

        $this->write('What time is it?');
        $this->runFor(0.2);

        $this->assertNothingHappened();
    }

    public function testAnswersOnlySkyWithoutAConsoleWhenThereAreReadOnlyServers(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '', 'READ_ONLY_GUILDS' => '900']);

        $this->write('What time is it?');
        $this->runFor(0.2);
        $this->assertNothingHappened();

        $this->write('What time is it?', self::SKY, 'Sky');
        $this->waitUntil(fn () => $this->sent !== [], 'the answer to Sky');
    }

    public function testSaysNothingToAMessageInAReadOnlyServer(): void
    {
        $this->setEnv(['READ_ONLY_GUILDS' => '900']);
        $this->connect();

        $this->write('<@999> what time is it?', guildId: '900');
        $this->runFor(0.2);

        $this->assertNothingHappened();
        $this->assertSame([], $this->logged(self::IGNORED));
    }

    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());

        return $link;
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame([], $this->sent, 'No answer.');
        $this->assertSame([], $this->events, 'No typing, history or message.');
        $this->assertSame([], $this->claudeCalls(), 'No Claude call.');
        $this->assertSame([], $this->cdn->requests, 'No download.');
    }
}
