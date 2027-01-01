<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Link;
use App\Voice\VoiceSession;
use App\Voice\VoiceTodos;
use Discord\Builders\Components\ComponentObject;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Interactions\Interaction;
use Discord\Voice\VoiceClient;
use Discord\WebSockets\Event;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Fixtures\FakeConsole;
use Tests\Fixtures\ManualTimers;

use function React\Async\await;
use function React\Promise\resolve;

/**
 * To-dos asked for by voice. What is said is only a draft: nothing reaches the console until whoever said it presses
 * the button, only people who may file to-dos are in such a call, and no audio of it is kept.
 */
final class VoiceTodosTest extends VoiceTestCase
{
    private FakeConsole $console;

    private ManualTimers $timers;

    /** @var list<string> Who the console lets file to-dos. */
    private array $allowed = ['555', '666'];

    /** @var list<array<string, mixed>> What the console was asked to add. */
    private array $filed = [];

    /** @var list<array{content: string, ephemeral: bool}> What was answered to presses of the buttons. */
    private array $answers = [];

    /** How many presses were told to wait for their answer. */
    private int $acknowledged = 0;

    /** @var list<mixed> The buttons each edited answer was left with. */
    private array $buttonsLeft = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->console = new FakeConsole();
        $this->console->response = $this->route(...);
        $keyFile = "{$this->recordings}/console.key";
        file_put_contents($keyFile, "voice-todo-key\n");
        $this->setEnv(['BOT_CONSOLE_URL' => $this->console->url, 'BOT_CONSOLE_KEY_FILE' => $keyFile, 'BOT_CONSOLE_STATE_FILE' => "{$this->recordings}/state/console.json"]);
        Link::reset();
    }

    protected function tearDown(): void
    {
        Link::reset();
        $this->console->close();
        parent::tearDown();
    }

    protected function loop(): LoopInterface
    {
        return $this->timers ??= new ManualTimers();
    }

    protected function waitUntil(callable $condition, string $what, float $timeout = 30.0): void
    {
        parent::waitUntil(function () use ($condition) {
            $this->timers->elapse(0.05);

            return $condition();
        }, $what, $timeout);
    }

    public function testASpokenToDoIsOnlyADraftUntilWhoeverSaidItPressesTheButton(): void
    {
        [$session, $vc] = $this->meeting('555', '666');

        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => $this->sent !== [], 'the draft to be posted');

        $this->assertSame(["To-do draft from <@555> (only they can file it):\n>>> fix the pause button."], $this->sent);
        $this->assertSame([], $this->filed, 'Nothing is filed for what was only said.');
        $this->assertSame([], $this->claudeCalls() === [] ? [] : array_filter($this->claudeCalls(), fn (array $call) => str_contains($call['prompt'], 'fix the pause button')), 'Claude is not asked about it.');

        // Someone else in the call can't file it.
        $this->press($session, '666', file: true);
        $this->assertSame([], $this->filed);
        $this->assertTrue($this->answers[0]['ephemeral']);

        // Through Discord's own event, as a real press arrives: the button under the draft is what is listening.
        $draft = $this->draftId($session);
        $this->discord->emit(Event::INTERACTION_CREATE, [$this->interaction('555', "todo-file-{$draft}"), $this->discord]);
        $this->waitUntil(fn () => count($this->answers) === 2, 'the to-do to be filed');

        $this->assertCount(1, $this->filed);
        $this->assertSame(['voice', '555', 'fix the pause button.'], [$this->filed[0]['source'], $this->filed[0]['author_id'], $this->filed[0]['text']]);
        $this->assertStringStartsWith('Added R-7.', $this->answers[1]['content']);
        $this->assertSame(1, $this->acknowledged, 'Filing can take longer than Discord waits.');
        $this->assertSame([[]], $this->buttonsLeft, 'The buttons are taken off an answered draft.');

        // A second press adds nothing.
        $this->press($session, '555', file: true, draft: $draft);
        $this->assertCount(1, $this->filed);
        $this->assertSame(VoiceTodos::GONE, $this->answers[2]['content']);
        $this->assertLogsNeverMention('pause button');
    }

    public function testADroppedDraftAddsNothing(): void
    {
        [$session, $vc] = $this->meeting('555');

        $this->says($vc, '555', 'Claude, create a task to fix the pause button.');
        $this->waitUntil(fn () => $this->sent !== [], 'the draft to be posted');
        $this->discord->emit(Event::INTERACTION_CREATE, [$this->interaction('555', "todo-drop-{$this->draftId($session)}"), $this->discord]);
        $this->waitUntil(fn () => $this->answers !== [], 'the draft to be dropped');

        $this->assertSame([], $this->filed);
        $this->assertSame(VoiceTodos::DROPPED, $this->answers[0]['content']);
    }

    public function testNothingIsDraftedWhileSomeoneInTheCallMayNotFileToDos(): void
    {
        [$session, $vc] = $this->meeting('555', '777');

        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => $this->sent !== [], 'the refusal to be posted');

        $this->assertSame([VoiceTodos::NOT_ALLOWED], $this->sent);
        $this->assertSame([], $this->drafts($session));
    }

    public function testNothingIsDraftedWhileSomeoneInTheCallOptedOutOfBeingRecorded(): void
    {
        [$session, $vc] = $this->meeting('555', '666');
        VoiceSession::optOut('666');

        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => in_array(VoiceTodos::NOT_ALLOWED, $this->sent, true), 'the refusal to be posted');

        $this->assertSame([], $this->drafts($session));
        VoiceSession::optIn('666');
    }

    public function testNothingIsDraftedWhenSomeoneWhoOptedOutJoinedSinceTheSentence(): void
    {
        [$session] = $this->meeting('555', '666');
        VoiceSession::optOut('666');

        // Who was there when it was said doesn't name them: who is there now does.
        (new ReflectionMethod(VoiceSession::class, 'takeTodo'))->invoke($session, '555', 'fix the pause button', ['555']);
        $this->waitUntil(fn () => in_array(VoiceTodos::NOT_ALLOWED, $this->sent, true), 'the refusal to be posted');

        $this->assertSame([], $this->drafts($session));
        VoiceSession::optIn('666');
    }

    public function testNothingIsDraftedWhenSomeoneWhoMayNotFileWasThereAndLeft(): void
    {
        [$session] = $this->meeting('555');

        (new ReflectionMethod(VoiceSession::class, 'takeTodo'))->invoke($session, '555', 'fix the pause button', ['555', '777']);
        $this->waitUntil(fn () => $this->sent !== [], 'the refusal to be posted');

        $this->assertSame([VoiceTodos::NOT_ALLOWED], $this->sent);
        $this->assertSame([], $this->drafts($session));
    }

    public function testNothingIsDraftedWhenWhoWasThereIsNotKnown(): void
    {
        [$session] = $this->meeting('555');

        (new ReflectionMethod(VoiceSession::class, 'takeTodo'))->invoke($session, '555', 'fix the pause button', null);
        $this->waitUntil(fn () => $this->sent !== [], 'the refusal to be posted');

        $this->assertSame([VoiceTodos::NOT_ALLOWED], $this->sent);
        $this->assertSame([], $this->drafts($session));
    }

    public function testAQuestionAboutTheToDoListIsStillAQuestion(): void
    {
        [$session, $vc] = $this->meeting('555');

        $this->says($vc, '555', 'Claude, what is on the to-do list?');
        $this->waitUntil(fn () => $this->claudeCalls() !== [] && $this->sent !== [], 'Claude to be asked');

        $this->assertSame([], $this->drafts($session));
    }

    public function testNoAudioIsKeptAndTheTranscriptGoesWithTheCall(): void
    {
        [$session, $vc] = $this->meeting('555');

        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => $this->sent !== [], 'the draft to be posted');

        $this->assertSame([], glob("{$session->directory}/555-*.wav"), 'No speaker audio is written.');
        $this->assertFileExists("{$session->directory}/transcript.txt");

        await($session->stop());
        $this->waitUntil(fn () => ! is_dir($session->directory), 'the call\'s folder to be deleted');
    }

    public function testAsksForTheWordsWhenTheSentenceHasNone(): void
    {
        [$session, $vc] = $this->meeting('555');

        $this->says($vc, '555', 'Claude, add a to-do.');
        $this->waitUntil(fn () => $this->sent !== [], 'the words to be asked for');

        $this->assertSame([VoiceTodos::NO_WORDS], $this->sent);
        $this->assertSame([], $this->drafts($session));
    }

    public function testNobodyMayFileWithoutAConsole(): void
    {
        $this->setEnv(['BOT_CONSOLE_URL' => '', 'BOT_CONSOLE_KEY_FILE' => '']);
        Link::reset();

        $this->assertFalse(VoiceTodos::allows($this->discord, ['555']));
    }

    public function testSaysThatNothingWasAddedWhenTheConsoleIsGoneByThePress(): void
    {
        [$session, $vc] = $this->meeting('555');
        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => $this->sent !== [], 'the draft to be posted');

        $this->setEnv(['BOT_CONSOLE_URL' => '', 'BOT_CONSOLE_KEY_FILE' => '']);
        Link::reset();
        $this->press($session, '555', file: true);

        $this->assertSame([], $this->filed);
        $this->assertSame('The console is not set up. Nothing was added.', $this->answers[0]['content']);
    }

    public function testSaysSoInTheLogWhenTheCallsFolderCannotBeDeleted(): void
    {
        [$session] = $this->meeting('555');
        // A folder whose file can't be taken out of it, as one of another user's would be.
        mkdir($locked = "{$session->directory}/locked");
        touch("{$locked}/file");
        chmod($locked, 0500);

        try {
            await($session->stop());
            $this->waitUntil(fn () => $this->logged('Could not delete the folder of a meeting for to-dos') !== [], 'the warning');
        } finally {
            chmod($locked, 0700);
        }

        $this->assertFileExists("{$locked}/file");
    }

    public function testACallNotStartedForToDosAnswersAsBefore(): void
    {
        $this->inCall('555');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->says($vc, '555', 'Claude, add a to-do: fix the pause button.');
        $this->waitUntil(fn () => $this->claudeCalls() !== [] && $this->sent !== [], 'Claude to be asked');

        $this->assertStringNotContainsString('To-do draft', implode("\n", $this->sent));
        await($session->stop());
        $this->assertFileExists("{$session->directory}/transcript.txt");
    }

    /**
     * A meeting for to-dos with these people in it, and the console's list already there.
     *
     * @return array{VoiceSession, VoiceClient}
     */
    private function meeting(string ...$userIds): array
    {
        await(Link::for($this->discord)->settings->refresh());
        $this->inCall(...$userIds);
        $vc = $this->voiceClient($channel = $this->voiceChannel());

        return [VoiceSession::start($vc, $channel, $this->discord, todos: true), $vc];
    }

    private function drafts(VoiceSession $session): array
    {
        $todos = (new ReflectionProperty(VoiceSession::class, 'todos'))->getValue($session);

        return (new ReflectionProperty(VoiceTodos::class, 'drafts'))->getValue($todos);
    }

    private function draftId(VoiceSession $session): string
    {
        return (string) array_key_first($this->drafts($session));
    }

    private function press(VoiceSession $session, string $userId, bool $file, ?string $draft = null): void
    {
        $todos = (new ReflectionProperty(VoiceSession::class, 'todos'))->getValue($session);

        await($todos->press($this->interaction($userId), $draft ?? $this->draftId($session), $file));
    }

    /**
     * A press of a button by someone.
     */
    private function interaction(string $userId, string $button = ''): Interaction
    {
        $interaction = static::getStubBuilder(Interaction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__get', '__isset', 'respondWithMessage', 'acknowledge', 'updateOriginalResponse', 'isResponded'])
            ->getStub();
        $attributes = fn (string $name) => match ($name) {
            'id' => '90000000000000000' . count($this->answers),
            'user' => (object) ['id' => $userId],
            'data' => (object) ['component_type' => ComponentObject::TYPE_BUTTON, 'custom_id' => $button],
            default => null,
        };
        $interaction->method('isResponded')->willReturn(true);
        $interaction->method('__get')->willReturnCallback($attributes);
        $interaction->method('__isset')->willReturnCallback(fn (string $name) => $attributes($name) !== null);
        $interaction->method('respondWithMessage')->willReturnCallback(function (MessageBuilder $message, bool $ephemeral = false): PromiseInterface {
            $this->answers[] = ['content' => $message->getContent(), 'ephemeral' => $ephemeral];

            return resolve(null);
        });
        $interaction->method('acknowledge')->willReturnCallback(function (): PromiseInterface {
            $this->acknowledged++;

            return resolve(null);
        });
        $interaction->method('updateOriginalResponse')->willReturnCallback(function (MessageBuilder $message): PromiseInterface {
            $this->answers[] = ['content' => $message->getContent(), 'ephemeral' => false];
            $this->buttonsLeft[] = $message->jsonSerialize()['components'] ?? null;

            return resolve(null);
        });

        return $interaction;
    }

    private function route(ServerRequestInterface $request): Response
    {
        $json = fn (array $body) => new Response(200, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $target = $request->getRequestTarget();

        if ($target === '/hmac/requests') {
            $this->filed[] = json_decode((string) $request->getBody(), true);

            return $json(['public_id' => 'R-' . (6 + count($this->filed)), 'over_cap' => false]);
        }

        return $json([
            'version' => 1,
            'config' => ['dm_relay' => false],
            'allowlist' => array_map(fn (string $id) => ['discord_id' => $id, 'role' => 'collaborator', 'scopes' => ['todo']], $this->allowed),
        ]);
    }
}
