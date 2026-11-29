<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Console\DmEvents;
use PHPUnit\Framework\TestCase;

final class DmEventsTest extends TestCase
{
    private string $keyFile;

    protected function setUp(): void
    {
        $this->keyFile = tempnam(sys_get_temp_dir(), 'dm-events-key-');
        file_put_contents($this->keyFile, "key\n");
    }

    protected function tearDown(): void
    {
        unlink($this->keyFile);
    }

    public function testAReportThatCannotBeEncodedIsLoggedAndNeverThrown(): void
    {
        $logged = [];
        $events = new DmEvents('http://127.0.0.1:1', $this->keyFile, function (string $level, string $message) use (&$logged) {
            $logged[] = [$level, $message];
        });

        $events->report(['reason' => "\xff"]);

        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0][0]);
        $this->assertStringStartsWith('Could not report a DM to the console: ', $logged[0][1]);
    }
}
