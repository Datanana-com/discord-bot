<?php

declare(strict_types=1);

namespace App\Commands\Global;

use App\Assistant\Todo;
use App\CommandAbstract;
use App\Console\Link;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Application\Command\Option;
use Discord\Parts\Interactions\Interaction;
use React\Promise\PromiseInterface;

final class TodoCommand extends CommandAbstract
{
    public string $description = 'Adds a request to the to-do list. Only some people can.';

    public array $options = [
        [
            'type' => Option::STRING,
            'name' => 'text',
            'description' => 'What is to be done.',
            'required' => true,
            'max_length' => Todo::MAX_TEXT,
        ],
        [
            'type' => Option::STRING,
            'name' => 'repo',
            'description' => 'The repository it is about.',
            'choices' => [
                ['name' => 'banana-game', 'value' => 'banana-game'],
                ['name' => 'datanana-api', 'value' => 'datanana-api'],
                ['name' => 'datanana-fe', 'value' => 'datanana-fe'],
                ['name' => 'discord-bot', 'value' => 'discord-bot'],
                ['name' => 'ops', 'value' => 'ops'],
                ['name' => 'tracker', 'value' => 'tracker'],
            ],
        ],
    ];

    public function handle(Interaction $interaction): ?PromiseInterface
    {
        $userId = (string) $interaction->user?->id;
        $link = Link::for($this->discord);

        // Whoever may not, or when there is no console, is told the same: nothing says what exists.
        if ($link === null || ! $link->settings->todos($userId)) {
            return $interaction->respondWithMessage(MessageBuilder::new()->setContent(Todo::NOT_AVAILABLE), ephemeral: true);
        }

        $given = [];

        foreach ($interaction->data?->options ?? [] as $option) {
            $given[$option->name] = (string) $option->value;
        }

        $text = $given['text'] ?? '';
        $repo = $given['repo'] ?? null;

        // Discord gives three seconds to answer, and the console is a call away: the answer is deferred.
        return $interaction->acknowledgeWithResponse(true)
            ->then(fn () => $link->todo->add((string) $interaction->id, $userId, $interaction->channel_id === null ? null : (string) $interaction->channel_id, $text, $repo))
            ->then(fn (string $reply) => $interaction->updateOriginalResponse(MessageBuilder::new()->setContent($reply)->setAllowedMentions(['parse' => []])));
    }
}
