<?php declare(strict_types = 1);

namespace Fixture;

use Closure;

final class Names
{

    public static function create(): self
    {
        return new self();
    }

    public function increment(): Closure
    {
        return static fn (int $number): int => $number + 1;
    }

}
