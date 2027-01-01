<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use React\Http\Message\Response;
use React\Promise\Deferred;
use Tests\Fixtures\FakeConsole;

/**
 * Every DM is reported to the bot console, so that its history shows it. Only ids, lengths and the outcome.
 */
final class DirectConsoleEventsTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    private const string KEY = 'k3y-with-ünicode and 0123abcd';

    private const string SAID = 'My secret plan is to ship the beta on Friday';

    private const string HEARD = 'When should we ship the beta?';

    private const string WARNING = 'Could not report a DM to the console: ';

    private FakeConsole $console;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
        $this->console = new FakeConsole();
        $this->keyFile = "{$this->recordings}/console.key";
        file_put_contents($this->keyFile, self::KEY . "\n");
        // The writer is Sky, who is answered also when the console's list cannot be got.
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $this->keyFile, 'SKY_DISCORD_ID' => '555']);
    }

    protected function tearDown(): void
    {
        // Sockets left open stay in the event loop, which PHP then keeps running when the tests are over.
        $this->console->close();
        $this->endDirectMessages();
        parent::tearDown();
    }

    public function testReportsAnAnsweredDmWithASignedRequestThatHoldsNoText(): void
    {
        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [] && $this->console->requests !== [], 'the answer and the report');

        $this->assertCount(1, $this->console->requests, 'One report for one DM.');
        $request = $this->console->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/hmac/dm-events', $request['path']);
        $this->assertSame('application/json', $request['headers']['content-type']);
        $this->assertSame('bot', $request['headers']['x-key-id']);

        // The signature is the console's: the key as text, the method, path, time and the hash of the exact body.
        $ts = $request['headers']['x-ts'];
        $this->assertEqualsWithDelta(time(), (int) $ts, 5);
        $this->assertSame(
            hash_hmac('sha256', "POST\n/hmac/dm-events\n{$ts}\n" . hash('sha256', $request['body']), self::KEY),
            $request['headers']['x-sig'],
        );

        $event = json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);
        $duration = $event['duration_ms'];
        $this->assertIsInt($duration);
        $this->assertSame([
            'discord_message_id' => '1100000000000000001',
            'author_id' => '555',
            'voice' => false,
            'text_len' => mb_strlen(self::SAID),
            'outcome' => 'answered',
            'reason' => null,
            'reply_len' => mb_strlen(self::ANSWER),
            'duration_ms' => $duration,
        ], $event);
        $this->assertSame($this->logged('Answered a DM')[0]['ms'], $duration, 'The duration is the one the log has.');

        // Metadata only.
        $this->assertStringNotContainsString('secret', $request['body']);
        $this->assertStringNotContainsString('beta', $request['body']);
        $this->assertStringNotContainsString('Friday', $request['body']);
        $this->assertSame([], $this->loggedProblems());
    }

    /**
     * @return array<string, array{callable(self): void, string}>
     */
    public static function brokenConsoles(): array
    {
        return [
            'nothing is listening' => [function (self $test) {
                $test->console->close();
                $test->setEnv(['BOT_CONSOLE_URL' => 'http://127.0.0.1:1']);
            }, 'Connection to tcp://127.0.0.1:1 failed'],
            'it answers 500' => [function (self $test) {
                $test->console->response = new Response(500, [], 'boom');
            }, 'HTTP status 500'],
            'it redirects' => [function (self $test) {
                $test->console->response = new Response(302, ['Location' => 'http://127.0.0.1:1/']);
            }, 'HTTP status 302'],
            'it never answers' => [function (self $test) {
                $test->console->response = fn () => (new Deferred())->promise();
            }, 'Request timed out after 3 seconds'],
            'the address is not one' => [function (self $test) {
                $test->setEnv(['BOT_CONSOLE_URL' => 'http://']);
            }, ''],
        ];
    }

    #[DataProvider('brokenConsoles')]
    public function testStillAnswersWhenTheConsoleCannotBeReached(callable $break, string $why): void
    {
        $break($this);

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->sent !== [], 'the answer');
        $this->assertSame([self::ANSWER], $this->sent);

        // The timeout is 3 seconds, which a test of a console that never answers waits for.
        $this->waitUntil(fn () => $this->loggedProblems() !== [], 'the warning');
        $problems = $this->loggedProblems();
        $this->assertCount(1, $problems);
        $this->assertStringStartsWith(self::WARNING . $why, $problems[0]);
        $this->assertStringNotContainsString('secret', $problems[0]);
        $this->assertCount(1, $this->logged('Answered a DM'));
    }

    public function testReportsNothingWhenNoConsoleIsSet(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '']);

        $this->chat(self::SAID);
        $this->write('');

        $this->assertSame([], $this->console->requests);
        $this->assertSame([], $this->loggedProblems());
    }

    #[DataProvider('missingKeys')]
    public function testReportsNothingAndWarnsOnceWithoutAKey(string $file): void
    {
        file_put_contents("{$this->recordings}/empty.key", " \n");
        $this->setEnv(['BOT_CONSOLE_KEY_FILE' => $file === 'empty' ? "{$this->recordings}/empty.key" : $file]);

        $this->chat(self::SAID);
        $this->chat('And again');

        $this->assertSame([], $this->console->requests);
        $this->assertCount(2, $this->logged('Answered a DM'));
        $this->assertSame([self::WARNING . 'the key file is missing, unreadable or empty.'], $this->loggedProblems());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingKeys(): array
    {
        return ['no file named' => [''], 'a file that is not there' => ['/this/key/does/not/exist'], 'an empty file' => ['empty']];
    }

    public function testReportsADmClaudeCouldNotAnswerAsFailed(): void
    {
        $this->setProcessEnv([
            'FAKE_CLAUDE_OUTPUT' => json_encode(['type' => 'result', 'is_error' => true, 'result' => 'Usage limit reached about ' . self::SAID]),
            'FAKE_CLAUDE_EXIT' => '1',
        ]);

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->console->requests !== [], 'the report');

        $event = $this->event();
        $this->assertSame(['failed', 'claude error', false, mb_strlen(self::SAID), null], [$event['outcome'], $event['reason'], $event['voice'], $event['text_len'], $event['reply_len']]);
        $this->assertIsInt($event['duration_ms']);
        $this->assertStringNotContainsString('Usage limit', $this->console->requests[0]['body'], 'Claude\'s error can quote what was said.');
        $this->assertStringNotContainsString('secret', $this->console->requests[0]['body']);
    }

    public function testReportsADmWhoseAnswerCouldNotBeSentAsFailedOnce(): void
    {
        $this->sendError = new \RuntimeException('Cannot send messages to this user');

        $this->write(self::SAID);
        $this->waitUntil(fn () => $this->console->requests !== [] && $this->loggedProblems() !== [], 'the report and the failure');

        $this->assertCount(1, $this->console->requests, 'One report for one DM.');
        $event = $this->event();
        $this->assertSame(['failed', 'answer not sent', false, mb_strlen(self::SAID), null], [$event['outcome'], $event['reason'], $event['voice'], $event['text_len'], $event['reply_len']]);
        $this->assertStringNotContainsString('secret', $this->console->requests[0]['body']);
    }

    public function testReportsAMessageWithoutTextAsIgnoredAndStillDropsIt(): void
    {
        $this->write('');
        $this->waitUntil(fn () => $this->console->requests !== [], 'the report');

        $this->assertSame([
            'discord_message_id' => '1100000000000000001',
            'author_id' => '555',
            'voice' => false,
            'text_len' => 0,
            'outcome' => 'ignored',
            'reason' => 'no text in message',
            'reply_len' => null,
            'duration_ms' => null,
        ], $this->event());
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->events, 'It was not answered, nor was the bot shown typing.');
        $this->assertFileDoesNotExist($this->claudeLog);
    }

    public function testReportsNothingForOtherBotsOrForServers(): void
    {
        $this->write('Hello from a bot', bot: true);
        $this->write('', bot: true);
        $this->write('Hello from a server', guildId: '100');
        $this->write('', guildId: '100');

        // A DM that is reported afterwards proves the others had their chance.
        $this->write('');
        $this->waitUntil(fn () => $this->console->requests !== [], 'the report');
        $this->assertCount(1, $this->console->requests);
        $this->assertSame([], $this->sent);
    }

    public function testReportsAVoiceMessageNothingCouldBeHeardInAsNotHeard(): void
    {
        $cdn = new \Tests\Fixtures\FakeCdn();
        $cdn->install();

        try {
            $this->setProcessEnv(['FAKE_WHISPER_OUTPUT' => '']);
            $this->writeVoice();
            $this->waitUntil(fn () => $this->console->requests !== [] && $this->sent !== [], 'the report and the reply');
        } finally {
            $cdn->close();
        }

        $this->assertSame(['not-heard', 'nothing heard', true, 0, null, null], $this->shape());
        $this->assertCount(1, $this->console->requests);
    }

    public function testReportsAVoiceMessageThatWasAnsweredWithWhatWasHeardLength(): void
    {
        $cdn = new \Tests\Fixtures\FakeCdn();
        $cdn->install();

        try {
            $this->setProcessEnv(['FAKE_WHISPER_OUTPUT' => self::HEARD]);
            $this->writeVoice();
            $this->waitUntil(fn () => $this->console->requests !== [] && $this->sent !== [], 'the report and the reply');
        } finally {
            $cdn->close();
        }

        $this->assertSame(['answered', null, true, mb_strlen(self::HEARD), mb_strlen(self::ANSWER)], array_slice($this->shape(), 0, 5));
        $this->assertStringNotContainsString('beta', $this->console->requests[0]['body']);
    }

    public function testReportsAVoiceMessageThatIsTooLongAsRefusedAndOneThatFailsAsFailed(): void
    {
        $cdn = new \Tests\Fixtures\FakeCdn();
        $cdn->install();

        try {
            // The audio itself is longer than 5 minutes, whatever its sender's app says.
            $this->setProcessEnv(['FAKE_FFMPEG_BYTES' => (string) (301 * 32000)]);
            $this->writeVoice(4.0);
            $this->waitUntil(fn () => count($this->console->requests) === 1 && $this->sent !== [], 'the first report');
            $this->assertSame(['refused', 'voice message too long', true, 0, null, null], $this->shape());

            $this->setProcessEnv(['FAKE_FFMPEG_BYTES' => '', 'FAKE_WHISPER_EXIT' => '1']);
            $this->writeVoice(4.0);
            $this->waitUntil(fn () => count($this->console->requests) === 2, 'the second report');
        } finally {
            $cdn->close();
        }

        $this->assertSame(['failed', 'voice message not transcribed', true, 0, null, null], $this->shape(1));
    }

    /**
     * @return array<string, mixed> What the console was told last, or the nth time.
     */
    private function event(int $nth = 0): array
    {
        return json_decode($this->console->requests[$nth]['body'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{string, string|null, bool, int, int|null, int|null}
     */
    private function shape(int $nth = 0): array
    {
        $event = $this->event($nth);

        return [$event['outcome'], $event['reason'], $event['voice'], $event['text_len'], $event['reply_len'], $event['duration_ms']];
    }
}
