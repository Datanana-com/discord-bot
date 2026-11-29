<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\GuildAllowlist;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertSame([true, true, true, false, false], array_map($allowed->allows(...), ['100', '200', '300', '400', '10']));
    }

    public function testAMessageOutsideOfAServerIsNotAboutOne(): void
    {
        $_ENV['ALLOWED_GUILDS'] = '100';

        $this->assertTrue(GuildAllowlist::fromEnv()->allows(null));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function lists(): array
    {
        return [
            'only mistakes' => ['my-server, abc', 0],
            'a mistake among IDs' => ['100, my-server', 1],
            'empty' => ['   ', 0],
        ];
    }

    #[DataProvider('lists')]
    public function testLeavesOutWhatIsNoServerId(string $value, int $count): void
    {
        $_ENV['ALLOWED_GUILDS'] = $value;
        $allowed = GuildAllowlist::fromEnv();

        $this->assertSame($count, $allowed->count());
        // A list with only mistakes is no list: it does not shut every server out.
        $this->assertSame($count === 0, $allowed->allows('999'));
    }
}
