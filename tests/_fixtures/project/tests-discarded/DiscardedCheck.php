<?php declare(strict_types = 1);

namespace Fixture;

use PHPUnit\Framework\TestCase;

final class DiscardedCheck extends TestCase
{

    public function testIncomplete(): void
    {
        (new Calculator())->divide(4, 2);

        self::markTestIncomplete('PHPUnit discards the coverage of an incomplete test');
    }

    public function testDivide(): void
    {
        self::assertSame(2.0, (new Calculator())->divide(4, 2));
    }

}
