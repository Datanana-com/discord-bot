<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Voice\VoiceSession;

use function React\Async\await;

/**
 * Two rules about who may be given what was said in a call. Alice is 555 and Bob 666.
 *
 * - Someone who opts out during a call: what they already said stays for the questions of that call, which die
 *   with it, and is taken out of everything that outlives it: transcript.txt, the summary and the memories.
 * - Someone is only given what was said while they were in the call, so a late joiner is not given what came
 *   before, and someone who left and came back is not given what was said meanwhile.
 */
final class VoiceOptOutLinesAndLateJoinersTest extends VoiceTestCase
{
    private const string BOBS_LINE = 'The vault code is 4711.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->usesMemoryWhenAsked('555', '666');
        $this->setProcessEnv(['FAKE_CLAUDE_OUTPUT_MEMORY' => $this->claudeSays('- Updated by Claude.')]);
    }

    public function testWhatSomeoneSaidBeforeOptingOutLeavesTheFileAndTheSummaryButStaysForQuestions(): void
    {
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->hearsNoAnswer($vc, $session, '666', self::BOBS_LINE);
        $this->hearsNoAnswer($vc, $session, '555', 'Noted, Bob.');
        $this->assertStringContainsString(self::BOBS_LINE, $this->transcript($session));

        VoiceSession::optOut('666');

        // What lasts has none of it, and what Alice said stays.
        $this->assertStringNotContainsString('4711', $this->transcript($session));
        $this->assertStringContainsString('Alice: Noted, Bob.', $this->transcript($session));

        // A live question during the call is still given it: everyone in the call heard it.
        $this->ask($vc, '555', 'Hey Claude, what was the vault code?');
        $this->assertStringContainsString('Bob: ' . self::BOBS_LINE, $this->claudeCalls()[0]['prompt']);
        // And a line written after that does not bring it back.
        $this->assertStringNotContainsString('4711', $this->transcript($session));

        await($session->stop());

        // The summary is made from the file.
        $summary = array_values(array_filter($this->claudeCalls(), fn (array $call) => str_contains($call['prompt'], 'Summarize the call.')));
        $this->assertCount(1, $summary);
        $this->assertStringNotContainsString('4711', $summary[0]['prompt']);
        $this->assertStringContainsString('Noted, Bob.', $summary[0]['prompt']);
        $this->assertSame([], $this->loggedProblems());
    }

    public function testWhatSomeoneSaidBeforeOptingOutIsNotRememberedWhenTheyOptBackIn(): void
    {
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->hearsNoAnswer($vc, $session, '666', self::BOBS_LINE);
        $this->hearsNoAnswer($vc, $session, '555', 'Noted, Bob.');
        VoiceSession::optOut('666');
        // Opting back in lifts the guard that skips every memory of a call someone who opted out was in.
        VoiceSession::optIn('666');

        await($session->stop());

        $updates = $this->memoryUpdates();
        $this->assertNotSame([], $updates, 'The memory of the two was updated.');

        foreach ($updates as $update) {
            $this->assertStringNotContainsString('4711', $update['prompt']);
        }

        $this->assertStringContainsString('Noted, Bob.', implode("\n", array_column($updates, 'prompt')));
    }

    public function testASummaryAlreadyBeingWrittenIsMadeAgainWhenSomeoneOptsOut(): void
    {
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);
        $this->hearsNoAnswer($vc, $session, '666', self::BOBS_LINE);
        $this->hearsNoAnswer($vc, $session, '555', 'Noted, Bob.');

        $this->setProcessEnv(['FAKE_CLAUDE_PAUSE' => '10']);
        $ended = $session->stop();
        $this->waitUntil(fn () => $this->claudeCalls() !== [], 'Claude to be asked for the summary');
        // Bob opts out while Claude writes the summary, which was asked of a file that held his line.
        VoiceSession::optOut('666');
        touch($this->claudeResume);
        await($ended);

        $summaries = array_values(array_filter($this->claudeCalls(), fn (array $call) => str_contains($call['prompt'], 'Summarize the call.')));
        $this->assertCount(2, $summaries, 'It was asked again.');
        $this->assertStringContainsString('4711', $summaries[0]['prompt']);
        $this->assertStringNotContainsString('4711', $summaries[1]['prompt']);
        $this->assertStringNotContainsString('4711', (string) file_get_contents("{$session->directory}/transcript.txt"));
        $this->assertCount(1, $this->sent, 'Only the second summary is posted.');
    }

    public function testSomeoneWhoJoinsLateIsNotGivenWhatWasSaidBeforeTheyCame(): void
    {
        $this->inCall('555');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->hearsNoAnswer($vc, $session, '555', 'We decided on pizza for Friday.');
        $this->joins('666');
        $this->ask($vc, '666', 'Hey Claude, what did they decide?');

        $prompt = $this->claudeCalls()[0]['prompt'];
        $this->assertStringNotContainsString('pizza', $prompt, 'It was said before Bob came.');
        $this->assertStringContainsString('Bob: Hey Claude, what did they decide?', $prompt);

        // Alice was there for all of it, and Bob's question and the answer were said while she was.
        $this->ask($vc, '555', 'Hey Claude, what did we decide?');
        $second = $this->claudeCalls()[1]['prompt'];
        $this->assertStringContainsString('pizza', $second);
        $this->assertStringContainsString('Bob: Hey Claude, what did they decide?', $second);

        // The file and the summary are the call's, not someone's view of it.
        $this->assertStringContainsString('pizza', $this->transcript($session));
        await($session->stop());
        $summary = array_values(array_filter($this->claudeCalls(), fn (array $call) => str_contains($call['prompt'], 'Summarize the call.')));
        $this->assertStringContainsString('pizza', $summary[0]['prompt']);
    }

    public function testSomeoneWhoLeftAndCameBackIsNotGivenWhatWasSaidMeanwhile(): void
    {
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->hearsNoAnswer($vc, $session, '555', 'Before you left, Bob.');
        $this->leaves('666');
        $this->hearsNoAnswer($vc, $session, '555', 'While you were away, Bob.');
        $this->joins('666');
        $this->hearsNoAnswer($vc, $session, '555', 'Now you are back, Bob.');
        $this->ask($vc, '666', 'Hey Claude, what did I miss?');

        $prompt = $this->claudeCalls()[0]['prompt'];
        $this->assertStringContainsString('Before you left, Bob.', $prompt);
        $this->assertStringNotContainsString('While you were away, Bob.', $prompt, 'The gap stays missing.');
        $this->assertStringContainsString('Now you are back, Bob.', $prompt);
    }

    public function testAnAnswerMadeFromSomeonesMemoryInFrontOfOthersLeavesTheCallWhenTheyForget(): void
    {
        $this->memory()->save('555', '- Is building a game called Bananas.');
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        // Bob is there, so the answer is not remembered with the group: it stays in the call, where everyone hears it.
        $this->ask($vc, '555', 'Hey Claude, what am I building?');
        $this->assertStringContainsString('Claude: It is a quarter past four.', $this->transcript($session));

        VoiceSession::forget('555');

        // The answer used Alice's memory, so it goes with it. Her own line is not taken out: Bob heard it.
        $this->assertStringNotContainsString('Claude:', $this->transcript($session));
        $this->assertStringContainsString('Alice: Hey Claude, what am I building?', $this->transcript($session));
        $this->ask($vc, '666', 'Hey Claude, anything else?');
        $this->assertStringNotContainsString('Claude: It is a quarter past four.', $this->claudeCalls()[1]['prompt']);

        await($session->stop());
        $summary = array_values(array_filter($this->claudeCalls(), fn (array $call) => str_contains($call['prompt'], 'Summarize the call.')));
        // Only the answer to Bob is left.
        $this->assertSame(1, substr_count($summary[0]['prompt'], 'Claude: It is a quarter past four.'));
    }

    public function testAnAnswerIsKeptWhenSomeoneElseForgetsTheirMemory(): void
    {
        $this->memory()->save('555', '- Is building a game called Bananas.');
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->ask($vc, '555', 'Hey Claude, what am I building?');
        // Bob's memory was no part of it.
        VoiceSession::forget('666');

        $this->assertStringContainsString('Claude: It is a quarter past four.', $this->transcript($session));
        await($session->stop());
    }

    public function testAnAnswerMadeFromAGroupMemoryLeavesTheCallWhenTheGroupForgets(): void
    {
        $this->memory()->save(['555', '666'], '- Alice and Bob plan a trip to Lisbon.');
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->ask($vc, '555', 'Hey Claude, where are we going?');
        $this->assertStringContainsString('Claude: It is a quarter past four.', $this->transcript($session));

        VoiceSession::forget(['555', '666']);

        $this->assertStringNotContainsString('Claude:', $this->transcript($session));
        await($session->stop());
    }

    public function testAnAnswerMadeFromOnePersonsMemoryIsKeptWhenTheGroupMemoryIsForgotten(): void
    {
        $this->memory()->save('555', '- Is building a game called Bananas.');
        $this->inCall('555', '666');
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->ask($vc, '555', 'Hey Claude, what am I building?');
        // Alice's memory was made into the answer, not the one of Alice and Bob together.
        VoiceSession::forget(['555', '666']);

        $this->assertStringContainsString('Claude: It is a quarter past four.', $this->transcript($session));
        await($session->stop());
    }

    public function testAnAnswerWrittenWhileTheMemoryItWasMadeFromIsForgottenIsNotAddedToTheCall(): void
    {
        $this->memory()->save('555', '- Is building a game called Bananas.');
        $this->inCall('555', '666');
        $this->setProcessEnv([
            'FAKE_CLAUDE_OUTPUT' => self::claudeStream('It is a quarter past four. ', 'Time for a cup of tea.'),
            'FAKE_CLAUDE_PAUSE' => '10',
        ]);
        $session = VoiceSession::start($vc = $this->voiceClient($channel = $this->voiceChannel()), $channel, $this->discord);

        $this->says($vc, '555', 'Hey Claude, what am I building?');
        $this->waitUntil(fn () => $this->played !== [], 'the first sentence to be spoken');
        VoiceSession::forget('555');
        touch($this->claudeResume);
        $this->waitUntil(fn () => $this->logged('Claude answered') !== [], 'Claude to finish');
        $this->runFor(0.5);

        $this->assertStringNotContainsString('Claude:', $this->transcript($session));
        await($session->stop());
    }
}
