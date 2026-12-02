<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Assistant\Relay;
use App\Console\Link;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\Deferred;
use Tests\Fixtures\FakeCdn;
use Tests\Fixtures\FakeConsole;

use function React\Async\await;
use function React\Async\delay;
use function React\Promise\resolve;

/**
 * An allowlisted person's DMs go to the Assistant through the bot console, and what the Assistant answers is posted
 * back as a reply. The console is a fake web server: what the bot asks it, and what it does with the answers.
 */
final class RelayTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    private const string KEY = 'k3y-with-ünicode and 0123abcd';

    private const string SAID = 'what is open on poke 225?';

    private const string ACK = '→ Assistant. The console has it. I will post the answer here.';

    private const string NOT_SENT = 'Nothing was sent to the Assistant.';

    private FakeConsole $console;

    private FakeCdn $cdn;

    private string $stateFile;

    /** @var array<string, mixed> What the console says its settings are. */
    private array $settings;

    /** @var array{0: int, 1: array<string, mixed>} What the console answers to a relay. */
    private array $relayAnswer = [200, ['ok' => true, 'relay_id' => 7, 'state' => 'received', 'duplicate' => false]];

    /** @var list<array<string, mixed>> What the console says is ready to be posted. */
    private array $pending = [];

    /** @var array{0: int, 1: array<string, mixed>} What it answers to an acknowledgement. */
    private array $ackAnswer = [200, ['ok' => true, 'state' => 'delivered']];

    /** @var list<array<string, mixed>> What the console says is ready to be sent as an outbound DM. */
    private array $outbound = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->setProcessEnv(['FAKE_WHISPER_OUTPUT' => self::SAID]);
        $this->cdn = new FakeCdn();
        $this->cdn->install();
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
        $this->console->close();
        $this->cdn->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    private static function settings(bool $relay = true, array $scopes = ['relay', 'todo'], string $role = 'sky', string $id = '555'): array
    {
        return [
            'version' => 3,
            'config' => ['dm_relay' => $relay, 'paused' => false],
            'allowlist' => [['discord_id' => $id, 'label' => 'Sky', 'role' => $role, 'scopes' => $scopes, 'added_at' => 'x', 'added_by' => 'x']],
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
            $request->getMethod() === 'GET' && str_starts_with($target, '/hmac/config') => self::json(200, $this->settings),
            $target === '/hmac/relays' => self::json(...$this->relayAnswer),
            $target === '/hmac/relays?pending=1' => self::json(200, ['relays' => $this->pending]),
            $target === '/hmac/relays/ack' => self::json(...$this->ackAnswer),
            $target === '/hmac/outdm?pending=1' => self::json(200, ['dms' => $this->outbound]),
            $target === '/hmac/outdm/ack' => self::json(200, ['ok' => true]),
            default => self::json(404, ['error' => 'no route', 'code' => 'no_route']),
        };
    }

    /**
     * The bot has the console's settings: it is started, and has asked.
     */
    private function connect(): Link
    {
        $link = Link::for($this->discord);
        $this->assertNotNull($link, 'The bot has a console.');
        await($link->settings->refresh());

        return $link;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function connectWith(array $settings): Link
    {
        $this->settings = $settings;

        return $this->connect();
    }

    /**
     * @return list<array{method: string, path: string, headers: array<string, string>, body: string}>
     */
    private function calls(string $path): array
    {
        return array_values(array_filter($this->console->requests, fn (array $request) => $request['path'] === $path));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function relayed(): array
    {
        return array_map(fn (array $request) => json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR), $this->calls('/hmac/relays'));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function answered(array $overrides = []): array
    {
        return [...['id' => 7, 'discord_message_id' => '1100000000000000001', 'author_id' => '555', 'state' => 'answered', 'reply' => 'Open: tracker PR 9.', 'reply_len' => 19, 'notice' => null], ...$overrides];
    }

    public function testSendsAnAllowlistedPersonsDmToTheConsoleAndAcknowledgesIt(): void
    {
        $this->connect();

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame([self::ACK], $this->sent, 'A fixed text that says where it went, and not that the Assistant has it.');
        $this->assertSame([[
            'discord_message_id' => '1100000000000000001',
            'author_id' => '555',
            'text' => self::SAID,
            'voice' => false,
        ]], $this->relayed());

        // Signed with the key as text, the method, the exact path, the time and the hash of the exact body.
        $request = $this->calls('/hmac/relays')[0];
        $ts = $request['headers']['x-ts'];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('bot', $request['headers']['x-key-id']);
        $this->assertSame('application/json', $request['headers']['content-type']);
        $this->assertSame(hash_hmac('sha256', "POST\n/hmac/relays\n{$ts}\n" . hash('sha256', $request['body']), self::KEY), $request['headers']['x-sig']);

        // It is a reply to the message, and Claude was not asked.
        $this->assertSame('1100000000000000001', $this->sentReferences[0]['message_id']);
        $this->assertSame([], $this->logged('Relayed pictures'), 'A message with no pictures says nothing about pictures.');
        $this->assertFileDoesNotExist($this->claudeLog);
        $this->assertSame([], $this->calls('/hmac/dm-events'), 'A relayed DM is not a chat the console is told about.');
        $this->assertSame([], $this->loggedProblems());
    }

    public function testTheKeyIsNeverLoggedOrSentAnywhere(): void
    {
        $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        foreach ($this->console->requests as $request) {
            $this->assertStringNotContainsString(self::KEY, $request['body'] . json_encode($request['headers']));
        }

        $this->assertStringNotContainsString(self::KEY, json_encode(array_map(fn ($record) => $record->message . json_encode($record->context), $this->logs->getRecords())));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function notAllowed(): array
    {
        return [
            'not on the allowlist' => [self::settings(id: '666'), '555'],
            'without the relay scope' => [self::settings(scopes: ['todo']), '555'],
            'not role sky' => [self::settings(role: 'agent'), '555'],
            'the relay is off' => [self::settings(relay: false), '555'],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('notAllowed')]
    public function testAnyoneElseGetsTheOrdinaryChat(array $settings, string $userId): void
    {
        $this->settings = $settings;
        $this->connect();

        $this->write(self::SAID, $userId);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays'));
    }

    /**
     * The console lets one person hold the role sky; the bot does not rely on that alone.
     *
     * @return array<string, array{string}>
     */
    public static function notSky(): array
    {
        return [
            'another ID is Sky' => ['999'],
            'no ID set' => [''],
        ];
    }

    #[DataProvider('notSky')]
    public function testTheRoleSkyOnlyCountsForTheIdTheBotIsToldIsSky(string $skyId): void
    {
        $this->setEnv(['SKY_DISCORD_ID' => $skyId]);
        $this->connect();

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays'));
        $this->assertFalse(Link::for($this->discord)->settings->mayReceive('555'));
        $this->assertFalse(Link::for($this->discord)->settings->isSky('555'));
    }

    public function testAnEmptyAllowlistWithTheRelayOnChangesNothingForAnyone(): void
    {
        // The state the console is live in when the bot first restarts with this code.
        $this->settings = ['version' => 1, 'config' => ['dm_relay' => true], 'allowlist' => []];
        $this->connect();

        $this->write(self::SAID);
        $this->write('chat: hello', '666');
        $this->writeVoice();
        $this->waitUntil(fn () => count($this->sent) === 3, 'the answers');

        $this->assertSame([self::ANSWER, self::ANSWER, "> 🎤 " . self::SAID . "\n" . self::ANSWER], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays'));
    }

    public function testEveryoneIsAnOrdinaryChatUntilTheSettingsArrive(): void
    {
        $this->assertNotNull(Link::for($this->discord));

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays'));
    }

    public function testKeepsTheLastSettingsWhenTheConsoleCannotBeAsked(): void
    {
        $link = $this->connect();
        $this->console->response = fn () => self::json(500, ['error' => 'boom', 'code' => 'internal']);
        await($link->settings->refresh());

        $this->console->response = $this->route(...);
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame([self::ACK], $this->sent, 'Still relayed: a console that fails once is not a person who may not.');
        $this->assertCount(1, $this->loggedProblems());
        $this->assertStringContainsString('HTTP status 500', $this->loggedProblems()[0]);
    }

    public function testAsksForTheSettingsSinceTheVersionItHas(): void
    {
        $link = $this->connect();
        $this->console->response = fn () => new Response(304);
        await($link->settings->refresh());

        $this->assertSame(['/hmac/config', '/hmac/config?since=3'], array_column($this->console->requests, 'path'));
        $this->assertTrue($link->relay->wants('555'), 'A 304 changes nothing.');
    }

    public function testTheConsoleHasTheLastWordOnWhoMayRelay(): void
    {
        $this->connect();
        $this->relayAnswer = [403, ['error' => 'not allowed', 'code' => 'not_allowed']];

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent, 'An ordinary chat, whatever the bot thought.');
    }

    public function testTheConsoleHasTheLastWordOnTheRelayBeingOn(): void
    {
        $this->connect();
        $this->relayAnswer = [403, ['error' => 'off', 'code' => 'relay_off']];

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testChatKeepsAMessageInTheOrdinaryChatWithoutThePrefix(): void
    {
        $this->connect();

        $this->write('chat: how is the weather?');
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays'));
        $this->assertStringEndsWith("Reply to this message from Alice:\n\nhow is the weather?", $this->lastPrompt());
    }

    public function testChatMeansNothingToSomeoneWhoCannotRelay(): void
    {
        $this->settings = self::settings(id: '666');
        $this->connect();

        $this->write('chat: how is the weather?');
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertStringEndsWith("Reply to this message from Alice:\n\nchat: how is the weather?", $this->lastPrompt());
    }

    public function testOneMessageIsOneRelayWhenDiscordDeliversItTwice(): void
    {
        $this->connect();

        $this->write(self::SAID, id: '1100000000000000099');
        $this->write(self::SAID, id: '1100000000000000099');
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        // Time for a second call, if the bot made one.
        $this->waitUntil(fn () => true, 'nothing');
        delay(0.3);

        $this->assertCount(1, $this->relayed());
        $this->assertSame([self::ACK], $this->sent);
    }

    public function testTheConsoleKnowingTheMessageAlreadyMeansItWasAcknowledgedThen(): void
    {
        $this->connect();
        $this->relayAnswer = [200, ['ok' => true, 'relay_id' => 7, 'state' => 'sent', 'duplicate' => true]];

        $this->write(self::SAID);
        $this->waitUntil(fn () => count($this->calls('/hmac/relays')) === 1, 'the relay');
        delay(0.3);

        $this->assertSame([], $this->sent);
    }

    public function testSaysSoWhenTheConsoleCannotBeReached(): void
    {
        $this->connect();
        $this->console->close();

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(['The console is not reachable. ' . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
        $this->assertCount(1, $this->loggedProblems(), 'Logged once, though it was tried twice.');
    }

    public function testAsksAgainOnceWhenTheConsoleDoesNotAnswerInTime(): void
    {
        $this->connect();
        $answers = 0;
        $this->console->response = function (ServerRequestInterface $request) use (&$answers) {
            if ($request->getRequestTarget() === '/hmac/relays' && ++$answers === 1) {
                return (new Deferred())->promise();
            }

            return $this->route($request);
        };

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement', 15.0);

        $this->assertSame([self::ACK], $this->sent);
        $this->assertCount(2, $this->relayed(), 'The same message, asked twice: the console takes it once.');
        $this->assertSame($this->relayed()[0], $this->relayed()[1]);
    }

    /**
     * @return array<string, array{int, array<string, mixed>, string}>
     */
    public static function refusals(): array
    {
        return [
            'too many an hour' => [429, ['code' => 'cap_hour'], 'Too many relays for now, try again later. '],
            'too many a day' => [429, ['code' => 'cap_day'], 'Too many relays for now, try again later. '],
            'too many open' => [429, ['code' => 'too_many_open'], 'The Assistant has earlier messages of yours open: wait for their answers. '],
            'paused' => [503, ['code' => 'paused'], 'Paused by Sky. '],
            'a bad request' => [400, ['code' => 'bad_request'], 'The console refused that message. '],
            'an error' => [500, ['code' => 'internal'], 'The console failed on that message. '],
            'a code it does not know' => [429, ['code' => 'something_new', 'error' => 'Secret: do not show'], 'Too many relays for now, try again later. '],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusals')]
    public function testSaysSoWhenTheConsoleRefuses(int $status, array $body, string $text): void
    {
        $this->connect();
        $this->relayAnswer = [$status, $body];

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame([$text . self::NOT_SENT], $this->sent, 'A text of the bot\'s own, never the console\'s words.');
    }

    public function testDoesNotSendWhatTheConsoleWouldRefuseForItsLength(): void
    {
        $this->connect();

        $this->write(str_repeat('a', 4001));
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(['That is longer than 4000 characters. ' . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
    }

    public function testSendsTheWordsOfAVoiceMessageAndQuotesWhatItHeard(): void
    {
        $this->connect();

        $this->writeVoice();
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame(["> 🎤 " . self::SAID . "\n" . self::ACK], $this->sent);
        $relayed = $this->relayed();
        $this->assertSame([['discord_message_id' => '1100000000000000001', 'author_id' => '555', 'text' => self::SAID, 'voice' => true]], $relayed, 'Only the words: no audio, no link to it.');
        $this->assertFileDoesNotExist($this->claudeLog);
        $this->assertSame([], $this->logged('Transcribed a voice message'), 'Not the chat\'s log line.');
        $this->assertSame(['user' => '555', 'characters' => mb_strlen(self::SAID)], array_intersect_key($this->logged('Transcribed a voice message for the relay')[0], ['user' => 1, 'characters' => 1]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noSpeech(): array
    {
        return [
            'nothing' => [''],
            'whisper\'s mark for silence' => ['[BLANK_AUDIO]'],
            'a phrase whisper makes up' => ['Thanks for watching!'],
            'another one' => ['Thank you.'],
        ];
    }

    #[DataProvider('noSpeech')]
    public function testSendsNothingForAVoiceMessageWithNoSpeechInIt(string $heard): void
    {
        $this->setProcessEnv(['FAKE_WHISPER_OUTPUT' => $heard]);
        $this->connect();

        $this->writeVoice();
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(["I couldn't hear anything in that voice message. " . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
    }

    public function testTellsWhenAVoiceMessageCannotBeTranscribed(): void
    {
        $this->setProcessEnv(['FAKE_WHISPER_EXIT' => '1']);
        $this->setEnv(['WHISPER_BINARY' => '/nonexistent/whisper']);
        $this->connect();

        $this->writeVoice();
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(["I couldn't transcribe that voice message. " . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
    }

    public function testRefusesAVoiceMessageThatIsTooLong(): void
    {
        $this->connect();

        $this->writeVoice(301.0);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertStringEndsWith(self::NOT_SENT, $this->sent[0]);
        $this->assertStringStartsWith('That voice message is longer than 5 minutes', $this->sent[0]);
        $this->assertSame([], $this->relayed());
    }

    public function testOnlyTheAuthorsOwnWordsAreSent(): void
    {
        $this->connect();

        // A forward has no text of its own: what it holds is someone else's words.
        $this->write('');
        // Bots and webhooks are never relayed, and nothing is said to them.
        $this->write(self::SAID, bot: true);
        // What is said in a server is not a DM.
        $this->write(self::SAID, guildId: self::GUILD_ID);
        $this->write(self::SAID, webhookId: '1234');
        delay(0.3);

        $this->assertSame([], $this->relayed());
        $this->assertSame([], $this->sent);
    }

    public function testMessagesWithMentionsAreSentAsTheyAreAndNeverPingAnyone(): void
    {
        $this->connect();
        $this->pending = [$this->answered(['reply' => 'Tell @everyone and <@123456789012345678> and <@&1234>.'])];

        $this->write('hi @everyone <@777>');
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->assertSame('hi @everyone <@777>', $this->relayed()[0]['text']);

        // Every message of the bot asserts that it allows no mentions: see ChatsInDirectMessages::dm().
        await($this->connect()->relay->deliver());
        $this->assertSame(['Tell @everyone and <@123456789012345678> and <@&1234>.'], array_slice($this->sent, 1));
    }

    public function testPostsTheAnswerAsAReplyAndAcknowledgesIt(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered()];

        await($link->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], $this->sent);
        $this->assertSame('1100000000000000001', $this->sentReferences[0]['message_id']);
        $this->assertFalse($this->sentReferences[0]['fail_if_not_exists'], 'A reply to a message that is gone is still posted.');
        $this->assertSame([], $this->sentFiles[0]);
        $this->assertSame([['id' => 7]], array_map(fn ($request) => json_decode($request['body'], true), $this->calls('/hmac/relays/ack')));
    }

    public function testPostsTheConsolesFixedNoticesAsTheyAre(): void
    {
        $link = $this->connect();
        $this->pending = [
            $this->answered(['id' => 8, 'state' => 'timeout', 'reply' => null, 'notice' => 'No reply yet. Check T3.']),
            $this->answered(['id' => 9, 'state' => 'failed', 'reply' => null, 'notice' => 'Assistant not reachable, nothing sent.']),
            $this->answered(['id' => 10, 'state' => 'failed', 'reply' => null, 'notice' => null]),
        ];

        await($link->relay->deliver());

        $this->assertSame(['No reply yet. Check T3.', 'Assistant not reachable, nothing sent.', 'The console failed on that message. ' . self::NOT_SENT], $this->sent);
        $this->assertCount(3, $this->calls('/hmac/relays/ack'));
    }

    public function testNeverPostsANotice_orAnythingElse_forARelayNotReadyYet(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['state' => 'sent', 'reply' => null]), ['id' => 'x'], 'junk'];

        await($link->relay->deliver());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->calls('/hmac/relays/ack'));
    }

    public function testSaysSoWhenTheAssistantAnsweredWithNothing(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['reply' => "  \n"])];

        await($link->relay->deliver());

        $this->assertSame(['The Assistant answered with nothing.'], $this->sent);
    }

    public function testPostsALongAnswerAsItsStartAndTheWholeInAFile(): void
    {
        $link = $this->connect();
        $answer = implode("\n", array_map(fn (int $i) => "Line {$i}: " . str_repeat('x', 60), range(1, 40)));
        $this->assertGreaterThan(1800, mb_strlen($answer));
        $this->pending = [$this->answered(['reply' => $answer])];

        await($link->relay->deliver());

        $this->assertCount(1, $this->sent);
        $this->assertLessThan(700, mb_strlen($this->sent[0]));
        $this->assertStringStartsWith("Line 1: ", $this->sent[0]);
        $this->assertStringEndsWith("\n… (the whole answer is in reply.txt)", $this->sent[0]);
        $this->assertStringNotContainsString('Line 40', $this->sent[0]);
        $this->assertStringNotContainsString("xx\nLine 9:", rtrim(explode("\n… (the", $this->sent[0])[0]) . 'x', 'Cut at a line break.');
        $this->assertSame([['reply.txt', $answer]], $this->sentFiles[0]);
    }

    public function testPostsAnAnswerOfExactlyTheLimitWhole(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['reply' => str_repeat('y', 1800)]), $this->answered(['id' => 8, 'reply' => str_repeat('z', 1801)])];

        await($link->relay->deliver());

        $this->assertSame(str_repeat('y', 1800), $this->sent[0]);
        $this->assertSame([], $this->sentFiles[0]);
        $this->assertSame('reply.txt', $this->sentFiles[1][0][0]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function leads(): array
    {
        $url = 'https://example.com/' . str_repeat('p', 100);

        return [
            'cut at a line break' => [str_repeat(str_repeat('a', 90) . "\n", 12), str_repeat(str_repeat('a', 90) . "\n", 5) . str_repeat('a', 90)],
            'never inside a code block' => [str_repeat('a', 300) . "\n```php\n" . str_repeat("echo 1;\n", 60) . "```\nend", str_repeat('a', 300)],
            'a long line is cut at a space' => [str_repeat('word ', 200), rtrim(str_repeat('word ', 120))],
            'never inside a link' => [str_repeat('a', 100) . ' ' . $url . str_repeat('p', 600), str_repeat('a', 100)],
            'a link glued to the text still leaves a start' => [str_repeat('a', 500) . $url . ' more', str_repeat('a', 500) . substr($url, 0, 100)],
            'a long line holding a code block is cut before it' => [str_repeat('a', 300) . ' ```php ' . str_repeat('b', 400), str_repeat('a', 300) . ' '],
        ];
    }

    #[DataProvider('leads')]
    public function testCutsTheStartOfALongAnswerWhereItIsSafe(string $text, string $lead): void
    {
        $this->assertSame(rtrim($lead), Relay::lead($text));
    }

    public function testPostsTheAnswerOnceWhenItsAcknowledgementFails(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered()];
        $this->ackAnswer = [500, ['code' => 'internal']];

        await($link->relay->deliver());
        await($link->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], $this->sent, 'Posted once, though the console keeps listing it.');
        $this->assertCount(2, $this->calls('/hmac/relays/ack'), 'Acknowledged again, meanwhile.');

        $this->ackAnswer = [200, ['ok' => true, 'state' => 'delivered']];
        await($link->relay->deliver());
        $this->assertSame(['Open: tracker PR 9.'], $this->sent);
        $this->assertCount(3, $this->calls('/hmac/relays/ack'));

        // Acknowledged: nothing is remembered of it any more.
        $this->assertSame([], json_decode(file_get_contents($this->stateFile), true)['posted']);
    }

    public function testPostsTheAnswerOnceWhenTheBotRestartsBeforeAcknowledgingIt(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered()];
        $this->ackAnswer = [500, ['code' => 'internal']];
        await($link->relay->deliver());
        $this->assertCount(1, $this->sent);

        // A new process: nothing is kept but the state file.
        Link::reset();
        $this->ackAnswer = [200, ['ok' => true, 'state' => 'delivered']];
        await($this->connect()->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], $this->sent, 'Not posted again.');
        $this->assertSame([7, 7], array_map(fn ($request) => json_decode($request['body'], true)['id'], $this->calls('/hmac/relays/ack')));
    }

    public function testPostsAnAnswerOnlyInTheDmOfSkyEvenWhenAnotherEntryHoldsTheRoleSky(): void
    {
        $this->settings['allowlist'][] = self::settings(id: '777')['allowlist'][0];
        $link = $this->connect();
        $this->pending = [
            $this->answered(['id' => 7, 'author_id' => '555', 'reply' => 'For five.']),
            $this->answered(['id' => 8, 'discord_message_id' => '1100000000000000002', 'author_id' => '777', 'reply' => 'For seven.']),
        ];

        await($link->relay->deliver());

        // The console holds the role sky for one person; if it ever listed two, the bot trusts only the ID it is told is Sky's.
        $this->assertSame(['sent 555'], $this->events);
        $this->assertSame(['For five.'], array_column($this->dms['555'], 'content'));
        $this->assertArrayNotHasKey('777', $this->dms);
    }

    public function testACorruptStateFileIsReplacedAndTheAnswerStillGoesOutOnce(): void
    {
        mkdir(dirname($this->stateFile), 0700, true);
        file_put_contents($this->stateFile, '{"cursor": "x", "posted": [');
        $link = $this->connect();
        $this->pending = [$this->answered()];
        $this->ackAnswer = [500, ['code' => 'internal']];

        await($link->relay->deliver());
        await($link->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], $this->sent, 'Only what the console lists is posted, and once.');
        $this->assertSame([7], json_decode(file_get_contents($this->stateFile), true)['posted'], 'The state file is whole again.');
    }

    public function testOnlyNewMessagesAreHandledNeverAnEditedOne(): void
    {
        // Discord's message update event is not handled at all: an edit never reaches the relay.
        $events = array_map(fn (string $file) => basename($file, '.php'), glob(__DIR__ . '/../../app/Events/*.php') ?: []);
        sort($events);

        $this->assertSame(['MessageCreate', 'VoiceStateUpdate'], $events);
    }

    /**
     * @return array<string, array{array<string, mixed>|null}>
     */
    public static function noLongerAllowed(): array
    {
        return [
            'removed from the allowlist' => [self::settings(id: '666')],
            'no longer role sky' => [self::settings(role: 'agent')],
            'the relay scope dropped' => [self::settings(scopes: ['todo'])],
            'the settings did not arrive yet' => [null],
        ];
    }

    /**
     * @param array<string, mixed>|null $settings
     */
    #[DataProvider('noLongerAllowed')]
    public function testPostsNothingForSomeoneWhoMayNoLongerRelay(?array $settings): void
    {
        $link = $settings === null ? Link::for($this->discord) : $this->connectWith($settings);
        $this->pending = [
            $this->answered(),
            $this->answered(['id' => 8, 'discord_message_id' => '1100000000000000002', 'state' => 'timeout', 'reply' => null, 'notice' => 'The Assistant did not answer in time.']),
        ];

        await($link->relay->deliver());
        await($link->relay->deliver());

        $this->assertSame([], $this->sent, 'Neither the answer nor the notice.');
        $this->assertSame([], $this->calls('/hmac/relays/ack'), 'Not acknowledged: the console still has them.');
        $this->assertCount(2, $this->loggedProblems(), 'Once for each relay, by number.');
        $this->assertStringContainsString('relay 7', $this->loggedProblems()[0]);
        $this->assertStringContainsString('relay 8', $this->loggedProblems()[1]);
    }

    public function testStillPostsAnAnswerAlreadyEarnedWhenTheRelayWasSwitchedOff(): void
    {
        $link = $this->connectWith(self::settings(relay: false));
        $this->pending = [$this->answered()];

        await($link->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], $this->sent);
        $this->assertCount(1, $this->calls('/hmac/relays/ack'));
    }

    public function testDeliversAnAnswerThatWaitedForTheBotToStart(): void
    {
        $this->pending = [$this->answered()];
        $link = $this->connect();

        // The timers the bot starts when it is ready.
        $link->start();
        $this->timers->elapse(10.0);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');

        $this->assertSame(['Open: tracker PR 9.'], $this->sent);
        $this->assertSame([30.0, 10.0, 60.0, 30.0, 10.0], array_values(array_filter($this->timers->pending(), fn (float $seconds) => in_array($seconds, [10.0, 30.0, 60.0], true))));
    }

    public function testTriesAgainOnTheNextPollWhenTheAnswerCannotBePosted(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered()];
        $this->sendError = new \RuntimeException('Missing Access');

        await($link->relay->deliver());

        $this->assertSame([], $this->calls('/hmac/relays/ack'), 'Not acknowledged: it was not posted.');
        $this->assertStringContainsString('Could not post relay 7: Missing Access', $this->loggedProblems()[0]);

        $this->sendError = null;
        await($link->relay->deliver());

        $this->assertSame(['Open: tracker PR 9.'], array_slice($this->sent, -1));
        $this->assertCount(1, $this->calls('/hmac/relays/ack'));
    }

    public function testOnePollAtATime(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered()];
        $held = new Deferred();
        $this->console->response = fn (ServerRequestInterface $request) => $request->getRequestTarget() === '/hmac/relays?pending=1'
            ? $held->promise()->then(fn () => $this->route($request))
            : $this->route($request);

        $first = $link->relay->deliver();
        await($link->relay->deliver());
        $held->resolve(null);
        await($first);

        $this->assertCount(1, $this->sent);
        $this->assertCount(1, $this->calls('/hmac/relays?pending=1'));
    }

    public function testKeepsWhatItCannotListAsItIs(): void
    {
        $link = $this->connect();
        $this->console->response = fn () => self::json(403, ['code' => 'scope', 'error' => 'scope']);

        await($link->relay->deliver());

        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('HTTP status 403', $this->loggedProblems()[0]);
    }

    public function testLogsOnlyIdsAndCountsNeverWhatWasSaidOrAnswered(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['reply' => 'A very private answer'])];
        $this->write('A very private question');
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        await($link->relay->deliver());

        $everything = json_encode(array_map(fn ($record) => $record->message . json_encode($record->context), $this->logs->getRecords()));
        $this->assertStringNotContainsString('private', $everything);
    }

    public function testNoConsoleMeansNoLink(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '']);

        $this->assertNull(Link::for($this->discord));

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testNoKeyMeansNoLink(): void
    {
        unlink("{$this->recordings}/console.key");

        $this->assertNull(Link::for($this->discord));
        $this->assertNull(Link::for($this->discord));

        $this->assertSame([], $this->loggedProblems(), 'The DM events say that the key is missing, once; the link adds nothing.');
    }

    public function testSaysSoWhenTheMessageCannotBeEncodedForTheConsole(): void
    {
        $this->connect();

        $this->write("broken \xB1\x31 text");
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(['The console failed on that message. ' . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
    }

    public function testLogsWhenAnAcknowledgementCannotBeSent(): void
    {
        $this->connect();
        $this->sendError = new \RuntimeException('Missing Access');

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->loggedProblems() !== [], 'the warning');

        $this->assertSame(['Could not send a DM: Missing Access'], $this->loggedProblems());
    }

    public function testOneSettingsRefreshAtATime(): void
    {
        $link = $this->connect();
        $before = count($this->calls('/hmac/config?since=3'));
        $first = $link->settings->refresh();
        await($link->settings->refresh());
        await($first);

        $this->assertSame($before + 1, count($this->calls('/hmac/config?since=3')));
    }

    public function testKeepsTheSettingsWhenTheConsoleSaysNothingUseful(): void
    {
        $link = $this->connect();
        $this->console->response = fn () => new Response(200, ['content-type' => 'application/json'], 'not json');
        await($link->settings->refresh());
        delay(0.1);

        $this->assertTrue($link->relay->wants('555'));
        $this->assertStringContainsString('the answer is not settings', $this->loggedProblems()[0]);
    }

    private const string PICTURE_URL = 'https://cdn.discordapp.com/attachments/1/2/picture.png?ex=abc&hm=def';

    private static function picture(string $name = 'picture.png', string $type = 'image/png', int $size = 12345, ?string $url = null): object
    {
        return (object) ['url' => $url ?? "https://cdn.discordapp.com/attachments/1/2/{$name}?ex=abc&hm=def", 'content_type' => $type, 'size' => $size, 'filename' => $name];
    }

    public function testRelaysPicturesAsWhereToFetchThemAndNeverFetchesThemItself(): void
    {
        $this->connect();

        $this->write(self::SAID, attachments: [self::picture('a.png'), self::picture('b.jpg', 'image/jpeg', 50)]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame([self::ACK], $this->sent);
        $this->assertSame([[
            'discord_message_id' => '1100000000000000001',
            'author_id' => '555',
            'text' => self::SAID,
            'voice' => false,
            'images' => [
                ['url' => 'https://cdn.discordapp.com/attachments/1/2/a.png?ex=abc&hm=def', 'size' => 12345, 'content_type' => 'image/png', 'index' => 1],
                ['url' => 'https://cdn.discordapp.com/attachments/1/2/b.jpg?ex=abc&hm=def', 'size' => 50, 'content_type' => 'image/jpeg', 'index' => 2],
            ],
        ]], $this->relayed(), 'Only where to fetch them, never their file names.');
        $this->assertSame([], $this->cdn->requests, 'The console fetches them, the bot does not.');
        $this->assertSame(['user' => '555', 'images' => 2, 'rejected' => 0], array_intersect_key($this->logged('Relayed pictures')[0], ['user' => 1, 'images' => 1, 'rejected' => 1]));
        $logged = json_encode(array_map(fn ($record) => [$record->message, $record->context], $this->logs->getRecords()), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('cdn.discordapp.com', $logged, 'No link in the logs: it is signed.');
        $this->assertSame([], $this->loggedProblems());
    }

    public function testRelaysAMessageWithPicturesAndNoText(): void
    {
        $this->connect();

        $this->write('', attachments: [self::picture()]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame([self::ACK], $this->sent);
        $this->assertSame('', $this->relayed()[0]['text']);
        $this->assertCount(1, $this->relayed()[0]['images']);
    }

    public function testASendWithoutAcceptedPicturesHasNoPicturesInIt(): void
    {
        $this->connect();

        $this->write(self::SAID, attachments: [self::picture('notes.pdf', 'application/pdf')]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertArrayNotHasKey('images', $this->relayed()[0], 'What the console took before is what it gets.');
        $this->assertSame(["Image 1 was not sent: it is not a PNG, JPEG, WebP or GIF.\n" . self::ACK], $this->sent);
    }

    /**
     * @return array<string, array{0: object, 1: string}>
     */
    public static function refusedPictures(): array
    {
        return [
            'a vector image' => [self::picture('x.svg', 'image/svg+xml'), 'it is not a PNG, JPEG, WebP or GIF.'],
            'a page' => [self::picture('x.png', 'text/html'), 'it is not a PNG, JPEG, WebP or GIF.'],
            'no type at all' => [(object) ['url' => self::PICTURE_URL, 'size' => 5], 'it is not a PNG, JPEG, WebP or GIF.'],
            'a type with a parameter' => [self::picture('x.png', 'image/png; charset=utf-8'), 'it is not a PNG, JPEG, WebP or GIF.'],
            'over 10 MB' => [self::picture('x.png', 'image/png', 10 * 1024 * 1024 + 1), 'it is bigger than 10 MB.'],
            'no size' => [(object) ['url' => self::PICTURE_URL, 'content_type' => 'image/png'], 'its size is not known.'],
            'another host' => [self::picture(url: 'https://evil.example.com/a.png'), 'it does not come from Discord.'],
            'a host that only starts like Discord\'s' => [self::picture(url: 'https://cdn.discordapp.com.evil.example/a.png'), 'it does not come from Discord.'],
            'plain http' => [self::picture(url: 'http://cdn.discordapp.com/a.png'), 'it does not come from Discord.'],
        ];
    }

    #[DataProvider('refusedPictures')]
    public function testSaysWhyAPictureIsNotSentAndSendsNothingWhenItWasAllThereWas(object $picture, string $reason): void
    {
        $this->connect();

        $this->write('', attachments: [$picture]);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(["Image 1 was not sent: {$reason}\n" . self::NOT_SENT], $this->sent);
        $this->assertSame([], $this->relayed());
        $this->assertSame([['user' => '555', 'images' => 0, 'rejected' => 1]], array_map(fn (array $context) => array_intersect_key($context, ['user' => 1, 'images' => 1, 'rejected' => 1]), $this->logged('Relayed pictures')));
    }

    #[DataProvider('refusedPictures')]
    public function testTheTextStillGoesWhenItsPictureIsRefused(object $picture, string $reason): void
    {
        $this->connect();

        $this->write(self::SAID, attachments: [$picture]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame(["Image 1 was not sent: {$reason}\n" . self::ACK], $this->sent);
        $this->assertSame(self::SAID, $this->relayed()[0]['text']);
        $this->assertArrayNotHasKey('images', $this->relayed()[0]);
    }

    public function testNamesEachPictureThatIsNotSentAndSendsTheOthers(): void
    {
        $this->connect();

        $this->write('look', attachments: [self::picture('a.png'), self::picture('b.svg', 'image/svg+xml'), self::picture('c.png'), self::picture('d.png', size: 11 * 1024 * 1024)]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame(["Image 2 was not sent: it is not a PNG, JPEG, WebP or GIF.\nImage 4 was not sent: it is bigger than 10 MB.\n" . self::ACK], $this->sent);
        $this->assertSame(['a.png', 'c.png'], array_map(fn (array $image) => basename(parse_url($image['url'], PHP_URL_PATH)), $this->relayed()[0]['images']));
        $this->assertSame([1, 3], array_column($this->relayed()[0]['images'], 'index'), 'Numbered by place in the message, so the notes of the console name the same picture.');
    }

    public function testSendsNoMoreThanEightPicturesAndSaysSoForTheRest(): void
    {
        $this->connect();

        $this->write('', attachments: array_map(fn (int $i) => self::picture("p{$i}.png"), range(1, 10)));
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertCount(8, $this->relayed()[0]['images']);
        $this->assertSame(["Image 9 was not sent: only 8 pictures go in one message.\nImage 10 was not sent: only 8 pictures go in one message.\n" . self::ACK], $this->sent);
    }

    public function testSendsExactlyTheLimitsAndAcceptsEveryAllowedType(): void
    {
        $this->connect();

        $this->write('', attachments: [self::picture('a', 'image/png', 10 * 1024 * 1024), self::picture('b', 'image/jpeg', 1), self::picture('c', 'image/webp'), self::picture('d', 'image/gif'), self::picture('e', 'IMAGE/PNG')]);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame([self::ACK], $this->sent);
        $this->assertSame(['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/png'], array_column($this->relayed()[0]['images'], 'content_type'));
    }

    public function testAVoiceMessageIsNotAPicture(): void
    {
        $this->connect();

        $this->writeVoice();
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertArrayNotHasKey('images', $this->relayed()[0], 'The audio of a voice message is not a picture.');
    }

    public function testAMessageWithNothingButAFileIsStillIgnoredForSomeoneWhoCannotRelay(): void
    {
        $this->connectWith(self::settings(relay: false));

        $this->write('', attachments: [self::picture()]);
        delay(0.3);

        $this->assertSame([], $this->relayed());
        $this->assertSame([], $this->sent, 'As before: no relay, no chat.');
        $this->assertFileDoesNotExist($this->claudeLog);
    }

    public function testTheTextStillGoesToAConsoleThatDoesNotTakePicturesYet(): void
    {
        $this->connect();
        $answers = [];
        $this->console->response = function (ServerRequestInterface $request) use (&$answers) {
            if ($request->getRequestTarget() === '/hmac/relays') {
                $body = json_decode((string) $request->getBody(), true);
                $answers[] = $body;

                return isset($body['images']) ? self::json(400, ['error' => 'unknown field: images', 'code' => 'bad_request']) : self::json(200, ['ok' => true, 'relay_id' => 7, 'state' => 'received', 'duplicate' => false]);
            }

            return $this->route($request);
        };

        $this->write(self::SAID, attachments: [self::picture()]);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(["The console does not take pictures yet. So only the text was sent.\n" . self::ACK], $this->sent);
        $this->assertCount(2, $answers);
        $this->assertArrayNotHasKey('images', $answers[1]);
        $this->assertSame(self::SAID, $answers[1]['text']);
    }

    public function testSendsNothingToAConsoleThatDoesNotTakePicturesWhenThereWasNoText(): void
    {
        $this->connect();
        $this->relayAnswer = [400, ['error' => 'unknown field: images', 'code' => 'bad_request']];

        $this->write('', attachments: [self::picture()]);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(['The console does not take pictures yet. ' . self::NOT_SENT], $this->sent);
        $this->assertCount(1, $this->relayed(), 'Not asked again: there is nothing to send without them.');
    }

    public function testPostsWhatTheConsoleSaysAboutPicturesItDroppedBeforeTheAnswer(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['reply' => 'Seen.', 'image_notes' => ['Image 2 was not sent: it is not a PNG, JPEG, WebP or GIF.']])];

        await($link->relay->deliver());

        $this->assertSame(["Image 2 was not sent: it is not a PNG, JPEG, WebP or GIF.\nSeen."], $this->sent);
    }

    public function testPostsThoseNotesWithANoticeToo(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['state' => 'failed', 'reply' => null, 'notice' => 'No image could be used. Nothing was sent to the Assistant.', 'image_notes' => ['Image 1 was not sent: it could not be downloaded.']])];

        await($link->relay->deliver());

        $this->assertSame(["Image 1 was not sent: it could not be downloaded.\nNo image could be used. Nothing was sent to the Assistant."], $this->sent);
    }

    public function testKeepsOnlyTextAmongTheNotes(): void
    {
        $link = $this->connect();
        $this->pending = [$this->answered(['reply' => 'Seen.', 'image_notes' => [['x' => 1], 5, '', 'ok']])];

        await($link->relay->deliver());

        $this->assertSame(["ok\nSeen."], $this->sent, 'An old console has no notes, a strange one has nothing the bot trusts.');
    }

    public function testPostsAtMostEightNotesOfAtMostTwoHundredCharacters(): void
    {
        $link = $this->connect();
        $notes = array_map(fn (int $n) => $n === 1 ? str_repeat('x', 300) : "note {$n}", range(1, 12));
        $this->pending = [$this->answered(['reply' => 'Seen.', 'image_notes' => $notes])];

        await($link->relay->deliver());

        $this->assertSame([str_repeat('x', 200) . "
note 2
note 3
note 4
note 5
note 6
note 7
note 8
Seen."], $this->sent);
    }

    public function testAnotherRefusalOfAMessageWithPicturesIsTheOrdinaryRefusal(): void
    {
        $this->connect();
        $this->relayAnswer = [400, ['error' => 'bad image url', 'code' => 'bad_request']];

        $this->write(self::SAID, attachments: [self::picture()]);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(['The console refused that message. ' . self::NOT_SENT], $this->sent);
        $this->assertCount(1, $this->relayed(), 'Not asked again.');
    }

    /**
     * @return int How many typing indicators the bot showed in the DM so far.
     */
    private function typingShown(): int
    {
        return count(array_filter($this->events, fn (string $event) => $event === 'typing 555'));
    }

    public function testShowsTypingFromTheRelayAndKeepsShowingItWhileTheAnswerIsAwaited(): void
    {
        $this->connect();

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->assertSame(['sent 555', 'typing 555'], $this->events, 'Typing starts when the console has the message.');
        $this->assertContains(8.0, $this->timers->pending(), 'Discord shows an indicator for about 10 seconds: it is sent again.');
        $this->assertContains(600.0, $this->timers->pending(), 'And it ends by itself.');

        $this->timers->elapse(8.0);
        $this->timers->elapse(8.0);

        $this->assertSame(3, $this->typingShown());
        $this->assertSame([['user' => '555']], $this->logged('Showing typing for a relay'));
        $this->assertSame([], $this->loggedProblems());
    }

    public function testShowsNoTypingForAMessageTheConsoleDidNotTake(): void
    {
        $this->connect();
        $this->relayAnswer = [429, ['error' => 'cap', 'code' => 'too_many_open']];

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the notice');

        $this->assertSame(0, $this->typingShown());
        $this->assertNotContains(8.0, $this->timers->pending());
    }

    public function testShowsNoTypingForAMessageTheConsoleAlreadyHad(): void
    {
        $this->connect();
        $this->relayAnswer = [200, ['ok' => true, 'relay_id' => 7, 'state' => 'sent', 'duplicate' => true]];

        $this->write(self::SAID);
        $this->waitUntil(fn () => count($this->calls('/hmac/relays')) === 1, 'the relay');
        delay(0.2);

        $this->assertSame(0, $this->typingShown(), 'The person was told, and shown typing, when it was first relayed.');
    }

    public function testStopsShowingTypingWhenTheAnswerIsPosted(): void
    {
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->pending = [$this->answered()];

        await($link->relay->deliver());

        $this->assertSame(1, $this->typingShown());
        $this->assertNotContains(8.0, $this->timers->pending());
        $this->assertNotContains(600.0, $this->timers->pending());
        $this->assertSame([['user' => '555', 'reason' => 'answered']], $this->logged('Stopped showing typing for a relay'));
        $this->assertSame(0, $this->timers->elapse(8.0), 'Nothing is left to show typing.');
    }

    public function testStopsShowingTypingWhenTheConsoleGaveTheRelayUp(): void
    {
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->pending = [$this->answered(['state' => 'timeout', 'reply' => null, 'notice' => 'No reply yet. Check T3.'])];

        await($link->relay->deliver());

        $this->assertSame(['No reply yet. Check T3.'], array_slice($this->sent, 1), 'The fixed notice is the end of the wait too.');
        $this->assertSame([['user' => '555', 'reason' => 'answered']], $this->logged('Stopped showing typing for a relay'));
        $this->assertNotContains(8.0, $this->timers->pending());
    }

    public function testKeepsShowingTypingWhileTheConsoleHasNothingForIt(): void
    {
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        // The answer of another message, which is posted in its own place.
        $this->pending = [$this->answered(['id' => 8, 'discord_message_id' => '1100000000000000009'])];

        await($link->relay->deliver());

        $this->assertContains(8.0, $this->timers->pending(), 'Its own answer has not come.');
        $this->assertSame([], $this->logged('Stopped showing typing for a relay'));
    }

    public function testStopsShowingTypingByItselfAfterTenMinutes(): void
    {
        $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');

        $this->timers->elapse(600.0);

        $this->assertNotContains(8.0, $this->timers->pending());
        $this->assertSame([['user' => '555', 'reason' => 'cap']], $this->logged('Stopped showing typing for a relay'));
        $this->assertSame(['sent 555', 'typing 555'], $this->events, 'Silently: nothing is said in the DM.');
        $this->assertSame(0, $this->timers->elapse(8.0));
    }

    public function testStopsShowingTypingWhenTheAuthorMayNoLongerRelay(): void
    {
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->pending = [$this->answered()];
        $this->settings = self::settings(scopes: ['todo']);
        $this->settings['version'] = 4;
        await($link->settings->refresh());

        await($link->relay->deliver());

        $this->assertSame([['user' => '555', 'reason' => 'withheld']], $this->logged('Stopped showing typing for a relay'));
        $this->assertNotContains(8.0, $this->timers->pending(), 'Nothing of theirs is posted, so nothing is awaited.');
    }

    public function testStopsShowingTypingWhenTheAssistantSendsThemADmOfItsOwn(): void
    {
        $this->settings = self::settings(scopes: ['relay', 'todo', 'dm_out']);
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->sending = resolve((object) ['id' => '1200000000000000001']);
        $this->outbound = [['id' => 4, 'to_id' => '555', 'text' => 'Done.', 'text_hash' => hash('sha256', 'Done.')]];

        await($link->outbound->deliver());

        $this->assertSame(['Done.'], array_slice($this->sent, 1));
        $this->assertSame([['user' => '555', 'reason' => 'outbound']], $this->logged('Stopped showing typing for a relay'));
        $this->assertNotContains(8.0, $this->timers->pending());
    }

    public function testAnOutboundDmToSomeoneElseLeavesTheTypingAlone(): void
    {
        $this->settings = self::settings(scopes: ['relay', 'todo', 'dm_out']);
        $this->settings['allowlist'][] = ['discord_id' => '777', 'label' => 'S', 'role' => 'collaborator', 'scopes' => ['dm_out'], 'added_at' => 'x', 'added_by' => 'x'];
        $link = $this->connect();
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the acknowledgement');
        $this->sending = resolve((object) ['id' => '1200000000000000001']);
        $this->outbound = [['id' => 4, 'to_id' => '777', 'text' => 'Hi.', 'text_hash' => hash('sha256', 'Hi.')]];

        await($link->outbound->deliver());

        $this->assertContains(8.0, $this->timers->pending(), 'Their own answer has not come.');
        $this->assertSame([], $this->logged('Stopped showing typing for a relay'));
        // The connection of the last request is closed on the next turn of the loop.
        delay(0.05);
    }
}
