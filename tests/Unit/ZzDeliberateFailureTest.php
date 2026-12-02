<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ZzDeliberateFailureTest extends TestCase
{
    public function testFailsOnPurpose(): void
    {
        $this->assertSame(1, 2, 'fail-first proof for the sharded CI, reverted right after');
    }
}
