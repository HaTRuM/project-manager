<?php

declare(strict_types=1);

use App\Modules\Clients\Support\Money;

it('parses euro amounts the way people type them in Spain', function (string $in, ?int $cents) {
    expect(Money::parseEuros($in))->toBe($cents);
})->with([
    ['500', 50000],
    ['350,50', 35050],
    ['1.200', 120000],
    ['1.200,00', 120000],
    ['12.345.678,9', 1234567890],
    ['1200.50', 120050],
    ['1.200 €', 120000],
    ['abc', null],
    ['-5', null],
    ['1,234', null],
]);
