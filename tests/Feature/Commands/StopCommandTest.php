<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Commands\Global\StopCommand;
use App\Voice\VoiceSession;
use PHPUnit\Framework\Attributes\DataProvider;

final class StopCommandTest extends CommandTestCase
{
    private const string MAY_NOT = 'Join the voice channel I am recording, or ask someone with the Manage Server permission, to stop it.';

    public function testStopsTheRecordingAndLeaves(): void
    {
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel, connected: true), $channel, $this->discord);
        $this->waitUntil(fn () => count($this->waitingClaudes()) === 1 && count($this->pipers()) === 1, 'Claude Code and Piper to be started');

        (new StopCommand($this->discord))->handle($this->interaction($channel));

        // Where the recording is kept is not said: it is a folder on the bot's machine.
        $this->assertSame([['content' => '⏹️ Stopped recording.', 'ephemeral' => false]], $this->responses);
        $this->assertStringNotContainsString($session->directory, $this->responses[0]['content']);
        $this->assertNull(VoiceSession::forGuild(self::GUILD_ID));

        // The programs the call kept running, for its next question and its next sentence, are ended with it.
        $this->waitUntil(
            fn () => ! $this->isRunning($this->waitingClaudes()[0]) && ! $this->isRunning($this->pipers()[0]),
            'Claude Code and Piper to end',
        );
        $this->assertSame([1, 1], [count($this->waitingClaudes()), count($this->pipers())]);
    }

    public function testSaysSoWhenNotRecording(): void
    {
        (new StopCommand($this->discord))->handle($this->interaction($this->voiceChannel()));

        $this->assertSame([['content' => 'I am not recording in this server.', 'ephemeral' => true]], $this->responses);
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function outsiders(): array
    {
        return [
            'in no voice channel' => [null],
            'in another voice channel' => ['300'],
        ];
    }

    #[DataProvider('outsiders')]
    public function testLeavesTheCallToThoseInItAndToWhoRunsTheServer(?string $elsewhere): void
    {
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel, connected: true), $channel, $this->discord);

        (new StopCommand($this->discord))->handle($this->interaction($elsewhere === null ? null : $this->voiceChannel($elsewhere)));

        $this->assertSame([['content' => self::MAY_NOT, 'ephemeral' => true]], $this->responses);
        $this->assertNotNull(VoiceSession::forGuild(self::GUILD_ID), 'The call goes on.');
        $session->stop();
    }

    /**
     * @return array<string, array{0: object}>
     */
    public static function whoRunTheServer(): array
    {
        return [
            'Manage Server' => [(object) ['manage_guild' => true, 'administrator' => false]],
            'an administrator' => [(object) ['manage_guild' => false, 'administrator' => true]],
        ];
    }

    #[DataProvider('whoRunTheServer')]
    public function testLetsWhoRunsTheServerStopACallTheyAreNotIn(object $permissions): void
    {
        $channel = $this->voiceChannel();
        VoiceSession::start($this->voiceClient($channel, connected: true), $channel, $this->discord);

        (new StopCommand($this->discord))->handle($this->interaction(null, permissions: $permissions));

        $this->assertSame([['content' => '⏹️ Stopped recording.', 'ephemeral' => false]], $this->responses);
        $this->assertNull(VoiceSession::forGuild(self::GUILD_ID));
    }

    public function testDoesNotLetOtherPermissionsStopACallTheyAreNotIn(): void
    {
        $channel = $this->voiceChannel();
        $session = VoiceSession::start($this->voiceClient($channel, connected: true), $channel, $this->discord);

        (new StopCommand($this->discord))->handle($this->interaction(null, permissions: (object) ['manage_guild' => false, 'administrator' => false]));

        $this->assertSame([['content' => self::MAY_NOT, 'ephemeral' => true]], $this->responses);
        $session->stop();
    }
}
