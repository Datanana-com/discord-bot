<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Voice\VoiceTodos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which sentences ask for a to-do. A false one costs a draft nobody wants, so plain talk about things to do asks for none.
 */
final class VoiceTodosParseTest extends TestCase
{
    public static function sentences(): array
    {
        return [
            'add' => [' , add a to-do: fix the pause button.', 'fix the pause button.'],
            'greeting and could you' => ['Hey , could you please create a task to update the docs', 'update the docs'],
            'new, without a verb' => ['new todo, rename the shop', 'rename the shop'],
            'another' => [' make another to do for the leaderboard', 'the leaderboard'],
            'no words' => [' , add a to-do.', ''],
            'talk about to-dos' => [' , what is on the to-do list?', null],
            'something to do' => [' , what can we do to fix it?', null],
            'not at the start' => [' , I think we should add a task for that', null],
            'another word' => [' , add a tasking order', null],
        ];
    }

    #[DataProvider('sentences')]
    public function testFindsTheToDoASentenceAsksFor(string $sentence, ?string $expected): void
    {
        $this->assertSame($expected, VoiceTodos::parse($sentence));
    }
}
