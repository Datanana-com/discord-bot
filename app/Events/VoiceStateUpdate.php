<?php

declare(strict_types=1);

namespace App\Events;

use App\EventAbstract;
use App\Voice\Meeting;
use App\Voice\VoiceSession;
use Discord\Discord;
use Discord\Parts\WebSockets\VoiceStateUpdate as VoiceState;

final class VoiceStateUpdate extends EventAbstract
{
    /**
     * Has the meetings made by /meet end once everyone has left them.
     *
     * @param VoiceState $state   Where someone is now: in which voice channel, or in none
     * @param Discord    $discord Discord class
     *
     * @return void
     */
    public function followMeetings(VoiceState $state, Discord $discord)
    {
        Meeting::follow($state);
    }

    /**
     * Adds whoever joins the channel of a call in progress to who was in the call: see {@see \App\Voice\Participants}.
     */
    public function followCallParticipants(VoiceState $state, Discord $discord)
    {
        VoiceSession::sawInChannel(
            (string) $state->guild_id,
            $state->channel_id === null ? null : (string) $state->channel_id,
            $state->user_id === null ? null : (string) $state->user_id,
            (bool) $state->user?->bot,
        );
    }
}
