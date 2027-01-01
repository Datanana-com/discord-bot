<?php

declare(strict_types=1);

namespace App\Events;

use App\Assistant\DirectChat;
use App\Assistant\Relay;
use App\Assistant\VoiceMessage;
use App\Console\DmAccess;
use App\Console\DmEvents;
use App\Console\Link;
use App\EventAbstract;
use Discord\Discord;
use Discord\Parts\Channel\Message;

final class MessageCreate extends EventAbstract
{
    /**
     * Has Claude answer direct messages, including voice messages. Nothing happens for messages in servers.
     *
     * The direct messages of someone the bot console lets relay are handed to the Assistant instead, unless
     * they start with "chat:".
     *
     * @param Message $message Message event object
     * @param Discord $discord Discord class
     *
     * @return void
     */
    public function answerDirectMessage(Message $message, Discord $discord)
    {
        // Bots are never answered, which includes this bot's own messages. Neither are webhooks.
        if ($message->guild_id !== null || $message->author === null || $message->author->bot || $message->webhook_id !== null) {
            return;
        }

        // Before anything else: someone who is not answered gets no text, no typing sign, no call to Claude, and
        // nothing they sent is downloaded or reported.
        if (! DmAccess::allows($discord, (string) $message->author->id)) {
            $discord->getLogger()->info('Ignored a DM from someone not on the allowlist', ['user' => (string) $message->author->id]);

            return;
        }

        $relay = Link::for($discord)?->relay;
        $relays = $relay !== null && $relay->wants((string) $message->author->id);

        // Neither are messages without text, such as a lone attachment, unless it is a voice message, or the
        // person's messages go to the Assistant, which takes pictures. The console is still told it came, so that
        // its history shows every DM.
        if ($message->content === '' && ! VoiceMessage::isOne($message) && ! ($relays && count($message->attachments ?? []) > 0)) {
            DmEvents::fromEnv(fn (string $level, string $text) => $discord->getLogger()->log($level, $text, ['user' => (string) $message->author->id]))
                ->report(DirectChat::event($message, false, 0, 'ignored', 'no text in message'));

            return;
        }

        if ($relays) {
            $chat = Relay::chatText($message);

            if ($chat === null) {
                $relay->handle($message);
            } else {
                DirectChat::receive($message, $discord, $chat);
            }

            return;
        }

        // A collaborator's reply to a DM from the Assistant also goes to it, as labelled data, when that is on. They get
        // the bot's own answer all the same.
        $forward = Link::for($discord)?->forward;

        if ($forward !== null && $forward->wants((string) $message->author->id)) {
            $forward->handle($message);
        }

        DirectChat::receive($message, $discord);
    }
}
