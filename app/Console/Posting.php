<?php

declare(strict_types=1);

namespace App\Console;

use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message\MessageReference;
use React\Promise\PromiseInterface;

/**
 * Posts what the console has to say in Discord: texts the bot wrote itself, or the Assistant's answer.
 *
 * Nothing in them can ping anyone, whatever they hold.
 */
final class Posting
{
    /**
     * @param string|null $replyTo The ID of the message the post answers, in the same channel.
     */
    public static function builder(Discord $discord, string $content, ?string $channelId = null, ?string $replyTo = null): MessageBuilder
    {
        $builder = MessageBuilder::new()->setContent($content)->setAllowedMentions(['parse' => []]);

        if ($replyTo !== null) {
            // A reply to a message that is gone is still posted.
            $builder->setMessageReference(new MessageReference($discord, [
                'type' => MessageReference::TYPE_DEFAULT,
                'message_id' => $replyTo,
                'channel_id' => $channelId,
                'fail_if_not_exists' => false,
            ]));
        }

        return $builder;
    }

    /**
     * A person's DM channel with the bot, wherever the person is.
     *
     * @return PromiseInterface<Channel>
     */
    public static function dm(Discord $discord, string $userId): PromiseInterface
    {
        return $discord->users->fetch($userId)->then(fn ($user) => $user->getPrivateChannel());
    }
}
