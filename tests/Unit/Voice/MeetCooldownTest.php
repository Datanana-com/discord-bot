<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Voice\MeetCooldown;
use PHPUnit\Framework\TestCase;

final class MeetCooldownTest extends TestCase
{
    private float $now = 5000.0;

    protected function setUp(): void
    {
        MeetCooldown::reset(fn () => $this->now);
    }

    protected function tearDown(): void
    {
        MeetCooldown::reset();
    }

    public function testOneMeetingEveryTenMinutes(): void
    {
        $this->assertSame(0, MeetCooldown::take('100', '555'));

        $this->now += 1;
        $this->assertSame(599, MeetCooldown::take('100', '555'));

        // Asking again does not push the time back.
        $this->now += 598.5;
        $this->assertSame(1, MeetCooldown::take('100', '555'), 'A part of a second still counts as one.');

        $this->now += 0.5;
        $this->assertSame(0, MeetCooldown::take('100', '555'), 'Ten minutes after the first.');
        $this->assertSame(600, MeetCooldown::take('100', '555'));
    }

    public function testEachPersonInEachServerHasTheirOwn(): void
    {
        $this->assertSame(0, MeetCooldown::take('100', '555'));

        $this->assertSame(0, MeetCooldown::take('100', '666'));
        $this->assertSame(0, MeetCooldown::take('200', '555'));
        $this->assertSame(600, MeetCooldown::take('100', '555'));
    }

    public function testAMeetingThatDidNotStartIsGivenBack(): void
    {
        MeetCooldown::take('100', '555');
        MeetCooldown::take('100', '666');

        MeetCooldown::release('100', '555');

        $this->assertSame(0, MeetCooldown::take('100', '555'));
        $this->assertSame(600, MeetCooldown::take('100', '666'), 'Only theirs.');
    }

    public function testResetForgetsEverybody(): void
    {
        MeetCooldown::take('100', '555');

        MeetCooldown::reset(fn () => $this->now);

        $this->assertSame(0, MeetCooldown::take('100', '555'));
    }

    public function testTheMachinesClockIsUsedWithoutOne(): void
    {
        MeetCooldown::reset();

        $this->assertSame(0, MeetCooldown::take('100', '555'));
        $this->assertGreaterThan(590, MeetCooldown::take('100', '555'));
    }
}
