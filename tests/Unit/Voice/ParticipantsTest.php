<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Voice\Participants;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ParticipantsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/participants-test-' . uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->directory}/*") ?: [] as $file) {
            chmod($file, 0644);
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testAFolderWithoutAListHasNone(): void
    {
        $this->assertNull(Participants::read($this->directory));
    }

    public function testKeepsWhoWasInTheCallOnceEach(): void
    {
        Participants::start($this->directory, ['555', '666', '555']);
        Participants::add($this->directory, '777');
        Participants::add($this->directory, '666');

        $this->assertSame(['555', '666', '777'], Participants::read($this->directory));
        // One user ID a line, nothing else.
        $this->assertSame("555\n666\n777\n", file_get_contents("{$this->directory}/participants.txt"));
    }

    public function testAListWithNobodyIsAListAllTheSame(): void
    {
        Participants::start($this->directory, []);

        $this->assertSame([], Participants::read($this->directory));
        $this->assertFalse(Participants::allows($this->directory, '555'), 'A call with a list nobody is on is open to nobody.');
    }

    public function testAddingToACallWithoutAListDoesNotGiveItOne(): void
    {
        // It would close a call that was open when it was recorded.
        Participants::add($this->directory, '555');

        $this->assertNull(Participants::read($this->directory));
        $this->assertTrue(Participants::allows($this->directory, '999'));
    }

    public function testOnlyThePeopleOnTheListAreAllowed(): void
    {
        Participants::start($this->directory, ['555']);

        $this->assertTrue(Participants::allows($this->directory, '555'));
        $this->assertFalse(Participants::allows($this->directory, '666'));
        // A user ID that is a prefix of one on the list is another person.
        $this->assertFalse(Participants::allows($this->directory, '55'));
        $this->assertFalse(Participants::allows($this->directory, null), 'Nobody who is not known is on a list.');
    }

    public function testACallWithoutAListIsOpenToEveryone(): void
    {
        $this->assertTrue(Participants::allows($this->directory, '555'));
        $this->assertTrue(Participants::allows($this->directory, null));
    }

    public function testSaysWhenTheListCannotBeWritten(): void
    {
        // A call that can't keep its list must not go on without it: it would be open to everyone.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not save who was in the call.');

        Participants::start("{$this->directory}/missing", ['555']);
    }

    public function testSaysWhenSomeoneCannotBeAdded(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes any file.');
        }

        Participants::start($this->directory, ['555']);
        chmod("{$this->directory}/participants.txt", 0444);

        $this->expectException(RuntimeException::class);

        Participants::add($this->directory, '666');
    }

    public function testTakesSomeoneOffTheList(): void
    {
        Participants::start($this->directory, ['555', '666']);

        Participants::remove($this->directory, '666');
        Participants::remove($this->directory, '777');

        $this->assertSame(['555'], Participants::read($this->directory));
    }

    public function testTakingSomeoneOffACallWithoutAListDoesNotGiveItOne(): void
    {
        Participants::remove($this->directory, '555');

        $this->assertNull(Participants::read($this->directory));
    }

    public function testIgnoresBlankLines(): void
    {
        file_put_contents("{$this->directory}/participants.txt", "\n555\r\n\n666\n");

        $this->assertSame(['555', '666'], Participants::read($this->directory));
    }

    public function testAListThatCannotBeReadIsAListNobodyIsOn(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads any file.');
        }

        Participants::start($this->directory, ['555']);
        chmod("{$this->directory}/participants.txt", 0000);

        // A call is never opened to everyone by a file that can't be read.
        $this->assertSame([], @Participants::read($this->directory));
        $this->assertFalse(Participants::allows($this->directory, '555'));
    }
}
