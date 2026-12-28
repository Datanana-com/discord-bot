<?php

declare(strict_types=1);

namespace App\Voice;

use App\Console\Link;
use Closure;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Interactions\Interaction;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\resolve;

/**
 * To-dos asked for by voice, in a meeting started with `/meet todos:True`.
 *
 * What is said is only ever a draft: speech is misheard, and nothing said is an instruction. The draft is posted in
 * the meeting's text channel, and only the person who said it can file it, with a button. Filing is what /todo does,
 * so the console decides who may, how often and what becomes of it. The words of a to-do are never logged.
 */
final class VoiceTodos
{
    public const string NOT_ALLOWED = 'I can\'t take to-dos while someone in the meeting may not file them.';

    public const string NO_WORDS = 'Say the to-do in the same sentence, as in "add a to-do: fix the pause button".';

    public const string DROPPED = 'Dropped. Nothing was added.';

    public const string GONE = 'This draft was already answered. Nothing more was added.';

    /** What fits in a message with the words around it. */
    private const int SHOWN = 1800;

    /** How long a draft can be answered: the same day. */
    private const float DRAFT_SECONDS = 86400.0;

    /**
     * What asks for a to-do, at the start of what was said once the wake word is out of it. A verb or "new" is needed:
     * "what is there to do" and "the to-do list" ask for nothing.
     */
    private const string ASKS = '/^[\s\p{P}]*(?:(?:hey|hi|ok|okay|so)\b[\s\p{P}]*)?(?:(?:can|could|would|will) you\s+)?(?:please\s+)?'
        . '(?:(?:add|file|create|make|open|note)\s+(?:(?:a|an|another)\s+)?(?:new\s+)?|new\s+)(?:to[\s-]?do|task)(?![\p{L}\p{N}])'
        . '(?:\s+(?:to|that|for)(?![\p{L}\p{N}]))?[\s\p{P}]*(?<request>.*)$/isu';

    /** @var array<string, array{user: string, text: string}> The drafts that nobody answered yet, by draft ID. */
    private array $drafts = [];

    /**
     * @param Closure(MessageBuilder): PromiseInterface $post Sends a message to the meeting's text channel. It never rejects.
     * @param Closure(string, string, array<string, mixed>=): void $log
     */
    public function __construct(
        private readonly Discord $discord,
        private readonly string $channelId,
        private readonly Closure $post,
        private readonly Closure $log,
    ) {
    }

    /**
     * The to-do a sentence asks for, without the wake word: its words, '' when it has none, null when it asks for none.
     */
    public static function parse(string $sentence): ?string
    {
        if (preg_match(self::ASKS, trim($sentence), $match) !== 1) {
            return null;
        }

        $request = trim($match['request']);

        return preg_match('/[\p{L}\p{N}]/u', $request) === 1 ? $request : '';
    }

    /**
     * Whether everyone named may file to-dos. Nobody may before the console's list arrives, or without a console.
     *
     * @param list<string> $userIds
     */
    public static function allows(Discord $discord, array $userIds): bool
    {
        $settings = Link::for($discord)?->settings;

        if ($settings === null || $userIds === []) {
            return false;
        }

        foreach ($userIds as $userId) {
            if (! $settings->todos($userId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Posts a draft of what someone asked for, with a button to file it and one to drop it.
     *
     * @return PromiseInterface<mixed>
     */
    public function draft(string $userId, string $text): PromiseInterface
    {
        if ($text === '') {
            return $this->say(self::NO_WORDS);
        }

        $draft = bin2hex(random_bytes(8));
        $this->drafts[$draft] = ['user' => $userId, 'text' => $text];
        ($this->log)('info', 'Drafted a to-do by voice', ['user' => $userId, 'characters' => mb_strlen($text)]);

        $file = Button::new(Button::STYLE_SUCCESS, "todo-file-{$draft}")->setLabel('File to-do')->setEmoji('✅')
            ->setListener(fn (Interaction $interaction) => $this->press($interaction, $draft, true), $this->discord, timeout: self::DRAFT_SECONDS);
        $drop = Button::new(Button::STYLE_SECONDARY, "todo-drop-{$draft}")->setLabel('Drop')
            ->setListener(fn (Interaction $interaction) => $this->press($interaction, $draft, false), $this->discord, timeout: self::DRAFT_SECONDS);

        $shown = mb_strlen($text) > self::SHOWN ? mb_substr($text, 0, self::SHOWN) . '…' : $text;

        return ($this->post)(
            MessageBuilder::new()
                ->setContent("To-do draft from <@{$userId}> (only they can file it):\n>>> {$shown}")
                ->addComponent(ActionRow::new()->addComponent($file)->addComponent($drop))
                // What was said must never ping anyone.
                ->setAllowedMentions(['parse' => []]),
        );
    }

    /**
     * Someone pressed one of a draft's buttons.
     *
     * @return PromiseInterface<mixed>
     */
    public function press(Interaction $interaction, string $draft, bool $file): PromiseInterface
    {
        $pressed = $this->drafts[$draft] ?? null;
        $userId = (string) $interaction->user?->id;

        if ($pressed === null) {
            return $interaction->respondWithMessage(MessageBuilder::new()->setContent(self::GONE), true);
        }

        if ($userId !== $pressed['user']) {
            return $interaction->respondWithMessage(MessageBuilder::new()->setContent('Only the person who said it can answer this draft.'), true);
        }

        // Taken before anything is awaited: a second press adds nothing.
        unset($this->drafts[$draft]);

        // Filing can take longer than the 3 seconds Discord waits for a response.
        return $interaction->acknowledge()
            ->then(function () use ($interaction, $pressed, $file): PromiseInterface {
                if (! $file) {
                    return resolve(self::DROPPED);
                }

                $todo = Link::for($this->discord)?->todo;

                return $todo === null
                    ? resolve('The console is not set up. Nothing was added.')
                    : $todo->add((string) $interaction->id, $pressed['user'], $this->channelId, $pressed['text'], null, 'voice');
            })
            ->then(fn (string $answer) => $interaction->updateOriginalResponse(
                MessageBuilder::new()->setContent($answer)->setComponents([])->setAllowedMentions(['parse' => []]),
            ))
            ->catch(fn (Throwable $e) => ($this->log)('warning', 'Could not answer a to-do draft: ' . $e->getMessage(), ['user' => $pressed['user']]));
    }

    /**
     * @return PromiseInterface<mixed>
     */
    public function say(string $text): PromiseInterface
    {
        return ($this->post)(MessageBuilder::new()->setContent($text)->setAllowedMentions(['parse' => []]));
    }
}
