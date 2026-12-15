<?php declare(strict_types = 1);

namespace Fixture;

function sign(int $number): string
{
    if ($number < 0) {
        return 'negative';
    }

    return 'positive';
}

final class Greeter
{

    public function greet(?string $name): string
    {
        if ($name === null) {
            return 'Hello';
        }

        return "Hello {$name}";
    }

}

if (sign(1) === 'positive') {
    $loaded = true;
}
