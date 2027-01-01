<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\GuildAllowlist;
use PHPUnit\Framework\TestCase;

final class GuildAllowlistTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['ALLOWED_GUILDS'], $_ENV['READ_ONLY_GUILDS']);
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

    public function testWithReadOnlyServersOnlyTheListedOnesAreWorkedIn(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100, 200, 900';
        $_ENV['READ_ONLY_GUILDS'] = '900';
        $allowed = GuildAllowlist::fromEnv();

        $this->assertTrue($allowed->isLocked());
        // A server in both lists is read-only.
        $this->assertSame([true, true, false, false], array_map($allowed->allows(...), ['100', '200', '900', '300']));
        $this->assertTrue($allowed->allows(null));
        $this->assertSame([true, false], [$allowed->isReadOnly('900'), $allowed->isReadOnly('100')]);
        // Only their members are loaded: a read-only server can have tens of thousands.
        $this->assertSame(['100', '200'], $allowed->membersToLoad());
    }

    public function testWithReadOnlyServersAWrongOrMissingListAllowsNoServer(): void
    {
        $_ENV['READ_ONLY_GUILDS'] = '900';
        $this->assertFalse(GuildAllowlist::fromEnv()->allows('100'), 'No list.');

        $_ENV['ALLOWED_GUILDS'] = '100, 20O';
        $this->assertFalse(GuildAllowlist::fromEnv()->allows('100'), 'A mistyped list.');
        $this->assertSame([], GuildAllowlist::fromEnv()->membersToLoad());
    }

    public function testAMistypedReadOnlyServerStillLocksAndIsToldApart(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100';
        $_ENV['READ_ONLY_GUILDS'] = '9O0';
        $allowed = GuildAllowlist::fromEnv();

        $this->assertTrue($allowed->isLocked());
        $this->assertSame(1, $allowed->readOnlyMistakes());
        $this->assertFalse($allowed->allows('900'));
    }

    public function testWithoutReadOnlyServersEveryMemberIsLoaded(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100';

        $this->assertFalse(GuildAllowlist::fromEnv()->isLocked());
        $this->assertTrue(GuildAllowlist::fromEnv()->membersToLoad());
    }

    public function testBlankIsNoMistake(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '   ';

        $this->assertSame(0, GuildAllowlist::fromEnv()->mistakes());
        $this->assertFalse(GuildAllowlist::fromEnv()->isSet());
    }
}
