<?php

declare(strict_types=1);

namespace App\Events;

use App\Assistant\DirectChat;
use App\Assistant\VoiceMessage;
use App\Console\DmEvents;
use App\EventAbstract;
use Discord\Discord;
use Discord\Parts\Channel\Message;

final class MessageCreate extends EventAbstract
{
    /**
     * Has Claude answer direct messages, including voice messages. Nothing happens for messages in servers.
     *
     * @param Message $message Message event object
     * @param Discord $discord Discord class
     *
     * @return void
     */
    public function answerDirectMessage(Message $message, Discord $discord)
    {
        // Bots are never answered, which includes this bot's own messages.
        if ($message->guild_id !== null || $message->author === null || $message->author->bot) {
            return;
        }

        // Neither are messages without text, such as a lone attachment, unless it is a voice message.
        // The console is still told it came, so that its history shows every DM.
        if ($message->content === '' && ! VoiceMessage::isOne($message)) {
            DmEvents::fromEnv(fn (string $level, string $text) => $discord->getLogger()->log($level, $text, ['user' => (string) $message->author->id]))
                ->report(DirectChat::event($message, false, 0, 'ignored', 'no text in message'));

            return;
        }

        DirectChat::receive($message, $discord);
    }
}
