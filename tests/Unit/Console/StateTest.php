<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Console\State;
use PHPUnit\Framework\TestCase;

final class StateTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/state-test-' . uniqid();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    private function state(string $file): State
    {
        return new State($file, function (string $level, string $message): void {
            $this->logged[] = "{$level}: {$message}";
        });
    }

    public function testStartsWithNothingKnown(): void
    {
        $state = $this->state("{$this->directory}/state.json");

        $this->assertNull($state->cursor());
        $this->assertFalse($state->posted(7));
    }

    public function testKeepsTheCursorAndThePostedRelaysInAPrivateFileOfNumbersOnly(): void
    {
        $file = "{$this->directory}/deeper/state.json";
        $state = $this->state($file);

        $state->setCursor(41);
        $state->markPosted(7);
        $state->markPosted(7);
        $state->markPosted(9);
        $state->forgetPosted(9);
        $state->markNoticePosted(3);
        $state->markNoticePosted(3);
        $state->markNoticePosted(4);
        $state->forgetNoticePosted(4);

        $this->assertSame('{"cursor":41,"posted":[7],"notices":[3]}', file_get_contents($file));
        $this->assertSame(0o600, fileperms($file) & 0o777);
        $this->assertFileDoesNotExist("{$file}.tmp");

        // A new process reads it.
        $again = $this->state($file);
        $this->assertSame(41, $again->cursor());
        $this->assertTrue($again->posted(7));
        $this->assertFalse($again->posted(9));
        $this->assertTrue($again->noticePosted(3));
        $this->assertFalse($again->noticePosted(4));
        $this->assertFalse($again->noticePosted(7), 'Notices and relays are numbered apart.');
        $this->assertFalse($again->posted(3));
        $this->assertSame([], $this->logged);
    }

    public function testRemembersTheLastTwoHundredNoticesAndReadsAFileFromBeforeNotices(): void
    {
        mkdir($this->directory);
        file_put_contents("{$this->directory}/old.json", '{"cursor":5,"posted":[7]}');
        $old = $this->state("{$this->directory}/old.json");
        $this->assertFalse($old->noticePosted(7));

        $state = $this->state("{$this->directory}/many.json");

        foreach (range(1, 205) as $number) {
            $state->markNoticePosted($number);
        }

        $this->assertFalse($state->noticePosted(5));
        $this->assertTrue($state->noticePosted(6));
        $this->assertTrue($state->noticePosted(205));
    }

    public function testReadsWhatIsUsableOfAFileSomeoneBroke(): void
    {
        mkdir($this->directory);
        file_put_contents("{$this->directory}/a.json", '{"cursor":"x","posted":[1,"2",3.5,4]}');
        file_put_contents("{$this->directory}/b.json", 'not json');

        $a = $this->state("{$this->directory}/a.json");
        $this->assertNull($a->cursor());
        $this->assertTrue($a->posted(1));
        $this->assertFalse($a->posted(2));
        $this->assertTrue($a->posted(4));
        $this->assertNull($this->state("{$this->directory}/b.json")->cursor());
    }

    public function testWithoutAFileItKeepsThingsInMemory(): void
    {
        $state = $this->state('');
        $state->setCursor(3);

        $this->assertSame(3, $state->cursor());
        $this->assertSame([], $this->logged);
    }

    public function testSaysSoWhenItsFolderCannotBeMade(): void
    {
        mkdir($this->directory);
        file_put_contents("{$this->directory}/file", 'x');

        $state = $this->state("{$this->directory}/file/state.json");
        $state->setCursor(3);

        $this->assertSame(['warning: Could not save the console state: its folder could not be created'], $this->logged);
        $this->assertSame(3, $state->cursor(), 'Still known in this run.');
    }

    public function testSaysSoWhenItCannotBeWritten(): void
    {
        mkdir("{$this->directory}/state.json.tmp", 0700, true);

        $this->state("{$this->directory}/state.json")->setCursor(3);

        $this->assertSame(['warning: Could not save the console state: it could not be written'], $this->logged);
    }
}
