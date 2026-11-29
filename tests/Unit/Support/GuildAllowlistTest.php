<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\GuildAllowlist;
use PHPUnit\Framework\TestCase;

final class GuildAllowlistTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['ALLOWED_GUILDS']);
    }

    public function testAllowsEveryServerWithoutAList(): void
    {
        $allowed = GuildAllowlist::fromEnv();

        $this->assertFalse($allowed->isSet());
        $this->assertTrue($allowed->allows('100'));
    }

    public function testOnlyAllowsTheServersInTheList(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100, 200 300,,100';
        $allowed = GuildAllowlist::fromEnv();

        $this->assertTrue($allowed->isSet());
        $this->assertSame(3, $allowed->count());
        $this->assertSame(0, $allowed->mistakes());
        $this->assertSame([true, true, true, false, false], array_map($allowed->allows(...), ['100', '200', '300', '400', '10']));
    }

    public function testAMessageOutsideOfAServerIsNotAboutOne(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100';

        $this->assertTrue(GuildAllowlist::fromEnv()->allows(null));
    }

    public function testOneEntryThatIsNoServerIdMakesTheWholeListNoList(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100, 20O, my-server';
        $allowed = GuildAllowlist::fromEnv();

        // Dropping only the typos would shut out the server the typo was meant for.
        $this->assertFalse($allowed->isSet());
        $this->assertSame(0, $allowed->count());
        $this->assertSame(2, $allowed->mistakes());
        $this->assertTrue($allowed->allows('100'));
        $this->assertTrue($allowed->allows('999'));
    }

    public function testBlankIsNoMistake(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '   ';

        $this->assertSame(0, GuildAllowlist::fromEnv()->mistakes());
        $this->assertFalse(GuildAllowlist::fromEnv()->isSet());
    }
}
