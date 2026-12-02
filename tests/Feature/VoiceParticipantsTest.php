<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Privacy\OptOuts;
use App\Voice\Participants;
use App\Voice\VoiceSession;

/**
 * Who was in a call is kept next to its transcript, for /recall: see {@see Participants}.
 */
final class VoiceParticipantsTest extends VoiceTestCase
{
    public function testKeepsWhoIsInTheChannelWhenTheCallStarts(): void
    {
        // Jukebox is a bot, and the bot itself is not a person in the call.
        $this->inCall('555', '1234', '666');
        $channel = $this->voiceChannel();

        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        $this->assertSame(['555', '666'], Participants::read($session->directory));
    }

    public function testAnEmptyChannelStillHasAList(): void
    {
        $channel = $this->voiceChannel();

        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        // Nobody else was there: the call is not one from before the lists, which is open to everyone.
        $this->assertSame([], Participants::read($session->directory));
        $this->assertFileExists("{$session->directory}/participants.txt");
    }

    public function testAddsWhoJoinsTheChannelOfTheCall(): void
    {
        $this->inCall('555');
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        VoiceSession::sawInChannel(self::GUILD_ID, '200', '666', false);
        VoiceSession::sawInChannel(self::GUILD_ID, '200', '666', false);
        VoiceSession::sawInChannel(self::GUILD_ID, '200', '555', false);

        $this->assertSame(['555', '666'], Participants::read($session->directory), 'Each once.');
    }

    public function testNobodyElseIsAdded(): void
    {
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        // Another channel, leaving a channel, a bot, the bot itself, nobody known, and a server with no call.
        VoiceSession::sawInChannel(self::GUILD_ID, '300', '666', false);
        VoiceSession::sawInChannel(self::GUILD_ID, null, '666', false);
        VoiceSession::sawInChannel(self::GUILD_ID, '200', '1234', true);
        VoiceSession::sawInChannel(self::GUILD_ID, '200', self::BOT_ID, false);
        VoiceSession::sawInChannel(self::GUILD_ID, '200', null, false);
        VoiceSession::sawInChannel('999999', '200', '666', false);

        $this->assertSame([], Participants::read($session->directory));
    }

    public function testAddsWhoIsHeardEvenWhenTheirVoiceStateWasMissed(): void
    {
        $this->inCall('555');
        $channel = $this->voiceChannel();
        $vc = $this->voiceClient($channel);
        $session = VoiceSession::start($vc, $channel, $this->discord);

        $this->speak($vc, 2, '666', 1.0);

        $this->assertSame(['555', '666'], Participants::read($session->directory));
    }

    public function testSomeoneWhoOptedOutIsNotOnTheList(): void
    {
        (new OptOuts())->add('666');
        $this->inCall('555', '666');
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        VoiceSession::sawInChannel(self::GUILD_ID, '200', '666', false);

        // Nothing of them is kept, not even that they were there.
        $this->assertSame(['555'], Participants::read($session->directory));
    }

    public function testSomeoneWhoOptsOutDuringTheCallIsTakenOffTheList(): void
    {
        $this->inCall('555', '666');
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);

        VoiceSession::optOut('666');

        $this->assertSame(['555'], Participants::read($session->directory));
    }

    public function testKeepsOptingOutWhenTheListCannotBeWritten(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes any file.');
        }

        $this->inCall('555', '666');
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);
        chmod("{$session->directory}/participants.txt", 0444);

        VoiceSession::optOut('666');

        $this->assertCount(1, $this->logged('Could not remove someone from who was in the call: Could not save who was in the call.'));

        chmod("{$session->directory}/participants.txt", 0644);
    }

    public function testKeepsRecordingWhenSomeoneCannotBeAdded(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes any file.');
        }

        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel), $channel, $this->discord);
        // The list can no longer be written.
        chmod("{$session->directory}/participants.txt", 0444);

        VoiceSession::sawInChannel(self::GUILD_ID, '200', '666', false);

        $this->assertCount(1, $this->logged('Could not add someone to who was in the call: Could not save who was in the call.'));
        $this->assertNotNull(VoiceSession::forGuild(self::GUILD_ID), 'The call goes on.');

        chmod("{$session->directory}/participants.txt", 0644);
    }
}
