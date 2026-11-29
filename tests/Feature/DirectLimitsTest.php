<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Assistant\DirectChat;
use App\Assistant\DirectLimits;
use Discord\Parts\Channel\Message;
use ReflectionProperty;
use Tests\Fixtures\FakeCdn;
use TypeError;

final class DirectLimitsTest extends VoiceTestCase
{
    use ChatsInDirectMessages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDirectMessages();
    }

    protected function tearDown(): void
    {
        $this->endDirectMessages();
        parent::tearDown();
    }

    public function testRefusesMessagesOverTheRateAndSaysSoOnce(): void
    {
        $this->setEnv(['DM_MESSAGES_PER_MINUTE' => '2']);

        $this->chat('One.');
        $this->chat('Two.');
        $asked = count($this->claudeCalls());

        // Without waiting for an answer: nothing is started for a message over the limit.
        $this->write('Three.');
        $this->write('Four.');

        $this->assertSame([self::ANSWER, self::ANSWER, DirectLimits::REFUSED], $this->sent, 'Told once, not for every message.');
        $this->assertCount($asked, $this->claudeCalls(), 'Claude was not asked.');
        $refused = $this->logged('Refused a DM');
        $this->assertCount(2, $refused);
        $this->assertSame(['user' => '555', 'limit' => 'rate'], $refused[0]);
        $this->assertLogsNeverMention('Three', 'Four');

        // A minute later the person is answered again, and told again if it happens again.
        DirectLimits::advance(61.0);
        $this->chat('Five.');
        $this->assertStringEndsWith("Reply to this message from Alice:\n\nFive.", $this->lastPrompt());
    }

    public function testOnePersonsRateDoesNotLimitAnother(): void
    {
        $this->setEnv(['DM_MESSAGES_PER_MINUTE' => '1']);

        $this->chat('One.');
        $this->write('Two.');
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');
        $this->waitUntil(fn () => count($this->sent) === 3, 'Bob to be answered');

        $this->assertSame([self::ANSWER, DirectLimits::REFUSED, self::ANSWER], $this->sent);
        $this->assertSame(['555'], array_column($this->logged('Refused a DM'), 'user'));
    }

    public function testRefusesMessagesOverTheDailyLimitUntilTheDayIsOver(): void
    {
        $this->setEnv(['DM_MESSAGES_PER_DAY' => '2']);

        $this->chat('One.');
        DirectLimits::advance(120.0);
        $this->chat('Two.');
        DirectLimits::advance(120.0);
        $this->write('Three.');

        $this->assertSame([self::ANSWER, self::ANSWER, DirectLimits::REFUSED], $this->sent);
        $this->assertSame('day', $this->logged('Refused a DM')[0]['limit']);

        DirectLimits::advance(86400.0);
        $this->chat('Four.');
        $this->assertStringEndsWith("Reply to this message from Alice:\n\nFour.", $this->lastPrompt());
    }

    public function testRefusesVoiceMessagesOverTheirOwnDailyLimitBeforeDownloadingThem(): void
    {
        $cdn = new FakeCdn();
        $cdn->install();

        try {
            $this->setEnv(['DM_VOICE_MESSAGES_PER_DAY' => '1']);
            $this->setProcessEnv(['FAKE_WHISPER_OUTPUT' => 'Hello there.']);

            $this->writeVoice();
            $this->waitUntil(fn () => $this->sent !== [], 'the answer');
            $this->writeVoice();

            $this->assertCount(2, $this->sent);
            $this->assertSame(DirectLimits::REFUSED, $this->sent[1]);
            $this->assertCount(1, $cdn->requests, 'The second voice message was not downloaded.');
            $this->assertSame('voice-day', $this->logged('Refused a DM')[0]['limit']);

            // Typed messages are still answered: only voice messages are limited this way.
            DirectLimits::advance(61.0);
            $this->chat('A typed one.');
            $this->assertStringEndsWith("Reply to this message from Alice:\n\nA typed one.", $this->lastPrompt());
        } finally {
            $cdn->close();
        }
    }

    public function testRefusesNewMessagesWhileTooManyAreBeingAnswered(): void
    {
        $this->setEnv(['DM_AT_ONCE' => '1']);
        $this->setProcessEnv(['FAKE_CLAUDE_DELAY' => '0.4']);

        $this->write('Hi, it is Alice.');
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');

        $this->assertSame([DirectLimits::REFUSED], $this->sent, 'Bob is told at once.');
        $this->assertSame('busy', $this->logged('Refused a DM')[0]['limit']);

        // Once Alice's message is answered, there is room again.
        $this->waitUntil(fn () => count($this->sent) === 2, 'Alice to be answered');
        $this->setProcessEnv(['FAKE_CLAUDE_DELAY' => '0']);
        $this->chat('Hi again, it is Bob.');
        $this->assertSame([DirectLimits::REFUSED, self::ANSWER, self::ANSWER], $this->sent);
    }

    public function testOnePersonDoesNotFillTheRoomOfEveryone(): void
    {
        $this->setEnv(['DM_MESSAGES_PER_MINUTE' => '100']);
        $this->setProcessEnv(['FAKE_CLAUDE_DELAY' => '0.4']);

        foreach (range(1, DirectLimits::PER_PERSON + 1) as $i) {
            $this->write("Message {$i}.");
        }

        $this->assertSame([DirectLimits::REFUSED], $this->sent, 'The fourth is turned down at once.');
        $this->assertSame('busy-self', $this->logged('Refused a DM')[0]['limit']);

        // Someone else is still answered, though Alice has three waiting.
        $this->setProcessEnv(['FAKE_CLAUDE_DELAY' => '0']);
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');
        $this->waitUntil(fn () => count($this->sent) >= 2, 'Bob to be answered');
        $this->assertSame([], array_slice($this->logged('Refused a DM'), 1));
    }

    public function testGivesTheRoomBackWhenAnAnswerFails(): void
    {
        $this->setEnv(['DM_AT_ONCE' => '1']);
        $this->setProcessEnv(['FAKE_CLAUDE_EXIT' => '1']);
        $this->write('Hi, it is Alice.');
        $this->waitUntil(fn () => $this->loggedProblems() !== [], 'the answer to fail');

        // The failed answer did not keep its place.
        $this->setProcessEnv(['FAKE_CLAUDE_EXIT' => '0']);
        $this->waitUntil(function () {
            $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');

            return in_array(self::ANSWER, $this->sent, true);
        }, 'room for Bob');
        $this->assertSame([], array_filter($this->logged('Refused a DM'), fn (array $c) => $c['limit'] !== 'busy'));
    }

    public function testGivesTheRoomBackWhenAChatCannotBeStarted(): void
    {
        $this->setEnv(['DM_AT_ONCE' => '1']);

        // A message with no text at all: what the chat does with it fails before it is queued.
        $message = static::getStubBuilder(Message::class)->disableOriginalConstructor()->onlyMethods(['__get', '__isset'])->getStub();
        $attributes = fn (string $name) => $name === 'author' ? (object) ['id' => '555', 'displayname' => 'Alice', 'bot' => false] : null;
        $message->method('__get')->willReturnCallback($attributes);
        $message->method('__isset')->willReturnCallback(fn (string $name) => $attributes($name) !== null);

        try {
            DirectChat::receive($message, $this->discord);
            $this->fail('The message should not have been taken.');
        } catch (TypeError) {
            $this->addToAssertionCount(1);
        }

        $this->chat('Hi, it is Alice.');
        $this->assertSame([self::ANSWER], $this->sent);
        $this->assertSame([], $this->logged('Refused a DM'));
    }

    public function testAFailureInAnAnswerDoesNotStopTheNextOne(): void
    {
        $this->setEnv(['DM_AT_ONCE' => '1']);

        // A message that can't be answered at all: it has no channel to answer in.
        $message = static::getStubBuilder(Message::class)->disableOriginalConstructor()->onlyMethods(['__get', '__isset'])->getStub();
        $attributes = fn (string $name) => match ($name) {
            'author' => (object) ['id' => '555', 'displayname' => 'Alice', 'bot' => false],
            'content' => 'Hi.',
            default => null,
        };
        $message->method('__get')->willReturnCallback($attributes);
        $message->method('__isset')->willReturnCallback(fn (string $name) => $attributes($name) !== null);
        DirectChat::receive($message, $this->discord);
        $this->waitUntil(fn () => $this->logged('Could not handle a DM') !== [], 'the failure to be logged');

        // It is logged without anything of the message, and the one after it is answered, with room for it.
        $this->assertSame(['TypeError'], array_column($this->logged('Could not handle a DM'), 'class'));
        $this->chat('Hi, it is Alice.');
        $this->assertSame([self::ANSWER], $this->sent);
    }

    public function testIgnoresLimitsThatAreNotWholeNumbers(): void
    {
        $this->setEnv(['DM_MESSAGES_PER_MINUTE' => '0', 'DM_AT_ONCE' => 'many']);

        // The defaults apply: a limit of 0 would refuse everyone, and "many" is no number.
        $this->chat('One.');
        $this->chat('Two.');

        $this->assertSame([self::ANSWER, self::ANSWER], $this->sent);
        $this->assertSame([], $this->logged('Refused a DM'));
    }

    public function testDropsAChatThatHasBeenIdleAndHasNothingLeftToDo(): void
    {
        $this->chat('One.');
        $this->assertSame(['555'], $this->chatUsers());

        // Its memory is not updated yet: the chat is kept, however long it has been quiet.
        DirectLimits::advance(7200.0);
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');
        $this->waitUntil(fn () => count($this->sent) === 2, 'Bob to be answered');
        $this->assertSame(['555', '666'], $this->chatUsers(), 'A chat that still has to update its memory stays.');

        // Both pauses end and both memories are updated.
        $updates = count($this->logged('Updated memory'));
        $this->assertSame(2, $this->timers->elapse(600.0), 'Both waits of ten minutes are over.');
        $this->waitUntil(fn () => count($this->logged('Updated memory')) >= $updates + 2, 'both memories');

        DirectLimits::advance(3601.0);
        $this->write('Hi, it is Carol.', userId: '777', name: 'Carol');
        $this->waitUntil(fn () => count($this->sent) === 3, 'Carol to be answered');

        $this->assertSame(['777'], $this->chatUsers(), 'Alice and Bob were quiet for an hour with nothing left to finish.');
        $counted = array_map('strval', array_keys((new ReflectionProperty(DirectLimits::class, 'recent'))->getValue()));
        $this->assertSame(['777'], $counted, 'What was counted of people who have been quiet for a minute is dropped too.');
    }

    public function testKeepsAChatWhoseMemoryIsStillToBeUpdated(): void
    {
        $this->chat('One.');

        // A day and more: past what a chat that failed to update its memory is kept for, so only the waiting update holds it.
        DirectLimits::advance(100000.0);
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');

        $this->assertContains('555', $this->chatUsers());
        $this->waitUntil(fn () => count($this->sent) === 2, 'Bob to be answered');
    }

    public function testKeepsAChatWhoseMemoryCouldNotBeUpdatedForADay(): void
    {
        $this->chat('One.');
        $this->setProcessEnv(['FAKE_CLAUDE_EXIT' => '1']);
        $this->assertSame(1, $this->timers->elapse(600.0));
        $this->waitUntil(fn () => $this->loggedProblems() !== [], 'the update to fail');
        $this->setProcessEnv(['FAKE_CLAUDE_EXIT' => '0']);

        // What was said is still to be remembered: the chat is kept for a day, not an hour.
        DirectLimits::advance(7200.0);
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');
        $this->waitUntil(fn () => count($this->sent) === 2, 'Bob to be answered');
        $this->assertContains('555', $this->chatUsers());

        DirectLimits::advance(90000.0);
        $this->write('Hi, it is Carol.', userId: '777', name: 'Carol');
        $this->waitUntil(fn () => count($this->sent) === 3, 'Carol to be answered');
        $this->assertNotContains('555', $this->chatUsers());
    }

    public function testKeepsAChatWithAMessageStillBeingAnswered(): void
    {
        $this->setProcessEnv(['FAKE_CLAUDE_DELAY' => '0.4']);

        $this->write('Hi, it is Alice.');
        // Nothing else holds it: what was said is forgotten and the update is cancelled.
        DirectChat::forget('555');
        DirectLimits::advance(100000.0);
        $this->write('Hi, it is Bob.', userId: '666', name: 'Bob');

        $this->assertContains('555', $this->chatUsers(), 'Alice is still waiting for her answer.');
        $this->waitUntil(fn () => count($this->sent) === 2, 'both answers');
    }

    /**
     * @return list<string> The people who have a chat.
     */
    private function chatUsers(): array
    {
        return array_map('strval', array_keys((new ReflectionProperty(DirectChat::class, 'chats'))->getValue()));
    }
}
