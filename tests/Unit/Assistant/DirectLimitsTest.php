<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Assistant\DirectLimits;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class DirectLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        DirectLimits::reset();
        unset($_ENV['DM_MESSAGES_PER_MINUTE'], $_ENV['DM_AT_ONCE'], $_ENV['DM_MESSAGES_PER_DAY']);
    }

    protected function tearDown(): void
    {
        DirectLimits::reset();
        unset($_ENV['DM_MESSAGES_PER_MINUTE'], $_ENV['DM_AT_ONCE'], $_ENV['DM_MESSAGES_PER_DAY']);
    }

    public function testCountsMessagesOverTheLastMinuteOnly(): void
    {
        $_ENV['DM_MESSAGES_PER_MINUTE'] = '2';

        $this->assertNull(DirectLimits::admit('1', false, 0.0));
        $this->assertNull(DirectLimits::admit('1', false, 30.0));
        $this->assertSame('rate', DirectLimits::admit('1', false, 59.0));
        $this->assertNull(DirectLimits::admit('1', false, 60.0), 'The first message is a minute old.');
    }

    public function testAMessageThatIsRefusedIsNotCounted(): void
    {
        $_ENV['DM_MESSAGES_PER_MINUTE'] = '1';

        $this->assertNull(DirectLimits::admit('1', false, 0.0));

        // Trying again and again does not push the end of the wait away.
        foreach ([10.0, 20.0, 30.0, 59.0] as $at) {
            $this->assertSame('rate', DirectLimits::admit('1', false, $at));
        }

        $this->assertNull(DirectLimits::admit('1', false, 60.0));
    }

    public function testAnswersAreCountedAsInFlightUntilDone(): void
    {
        $_ENV['DM_AT_ONCE'] = '2';

        $this->assertNull(DirectLimits::admit('1', false, 0.0));
        $this->assertNull(DirectLimits::admit('2', false, 0.0));
        $this->assertSame('busy', DirectLimits::admit('3', false, 0.0));

        DirectLimits::done('1');
        $this->assertNull(DirectLimits::admit('3', false, 0.0));

        // More answers done than started never makes room for more than the limit.
        foreach (['1', '1', '2', '3', '3'] as $userId) {
            DirectLimits::done($userId);
        }

        $this->assertNull(DirectLimits::admit('4', false, 0.0));
        $this->assertNull(DirectLimits::admit('5', false, 0.0));
        $this->assertSame('busy', DirectLimits::admit('6', false, 0.0));
    }

    public function testOnePersonCannotFillTheRoomOfEveryone(): void
    {
        $_ENV['DM_MESSAGES_PER_MINUTE'] = '100';

        foreach (range(1, DirectLimits::PER_PERSON) as $i) {
            $this->assertNull(DirectLimits::admit('1', false, 0.0));
        }

        $this->assertSame('busy-self', DirectLimits::admit('1', false, 0.0));
        $this->assertNull(DirectLimits::admit('2', false, 0.0), 'Someone else still has room.');

        DirectLimits::done('1');
        $this->assertNull(DirectLimits::admit('1', false, 0.0));
    }

    public function testCountsADayFromTheFirstMessageOfIt(): void
    {
        $_ENV['DM_MESSAGES_PER_DAY'] = '1';

        $this->assertNull(DirectLimits::admit('1', false, 0.0));
        $this->assertSame('day', DirectLimits::admit('1', false, 86399.0));
        $this->assertNull(DirectLimits::admit('1', false, 86400.0));
        $this->assertSame('day', DirectLimits::admit('1', false, 86401.0));
    }

    public function testTellsAPersonOnceAWindow(): void
    {
        $this->assertTrue(DirectLimits::mayTell('1', 100.0));
        $this->assertFalse(DirectLimits::mayTell('1', 159.0));
        $this->assertTrue(DirectLimits::mayTell('2', 100.0));
        $this->assertTrue(DirectLimits::mayTell('1', 160.0));
    }

    public function testForgetsPeopleWhoseCountsAreOver(): void
    {
        DirectLimits::admit('old', false, 0.0);
        DirectLimits::admit('new', false, 90000.0);
        DirectLimits::mayTell('old', 0.0);
        DirectLimits::mayTell('new', 90000.0);

        DirectLimits::forgetIdle(90010.0);

        foreach (['recent', 'days', 'told'] as $name) {
            $this->assertSame(['new'], array_keys((new ReflectionProperty(DirectLimits::class, $name))->getValue()), $name);
        }
    }

    public function testForgetsAPersonWhoseRecentMessagesAreAllOld(): void
    {
        DirectLimits::admit('1', false, 0.0);
        (new ReflectionProperty(DirectLimits::class, 'recent'))->setValue(null, ['1' => [], '2' => [5.0]]);

        DirectLimits::forgetIdle(10.0);

        $this->assertSame(['2'], array_map('strval', array_keys((new ReflectionProperty(DirectLimits::class, 'recent'))->getValue())));
    }
}
