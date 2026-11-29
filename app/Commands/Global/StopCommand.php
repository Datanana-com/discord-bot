<?php

declare(strict_types=1);

namespace App\Commands\Global;

use App\CommandAbstract;
use App\Voice\VoiceSession;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Interactions\Interaction;
use React\Promise\PromiseInterface;

final class StopCommand extends CommandAbstract
{
    public string $description = 'Stops recording and leaves the voice channel.';

    public function handle(Interaction $interaction): ?PromiseInterface
    {
        $session = VoiceSession::forGuild((string) $interaction->guild_id);

        if ($session === null) {
            return $interaction->respondWithMessage(MessageBuilder::new()->setContent('I am not recording in this server.'), ephemeral: true);
        }

        // Whoever is in the call may end it, and so may whoever runs the server: someone who is not in it
        // could otherwise end it from any channel of the server.
        $voiceChannel = $interaction->member?->getVoiceChannel();
        $permissions = $interaction->member?->permissions;

        if (! ($voiceChannel instanceof Channel && $session->records($voiceChannel)) && ! $permissions?->manage_guild && ! $permissions?->administrator) {
            return $interaction->respondWithMessage(MessageBuilder::new()->setContent('Join the voice channel I am recording, or ask someone with the Manage Server permission, to stop it.'), ephemeral: true);
        }

        $session->stop();

        // The folder is on the bot's machine: whoever stopped the call has no use for where it is.
        return $interaction->respondWithMessage(MessageBuilder::new()->setContent('⏹️ Stopped recording.'));
    }
}
