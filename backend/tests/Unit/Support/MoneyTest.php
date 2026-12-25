<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;
use App\Support\Money;

it('parses positive EGP amounts into piasters', fn (string $in, int $p) => expect(Money::parsePositive($in)->piasters)->toBe($p))
    ->with([['5000', 500000], ['5,000', 500000], ['197.25', 19725], ['197.5', 19750], ['٥٠٠٠', 500000], [' 22,500.00 ', 2250000]]);
it('rejects invalid amounts', fn (string $in) => expect(fn () => Money::parsePositive($in))->toThrow(InvalidValue::class))
    ->with(['', 'abc', '0', '0.00', '-5', '1.234', '5,00', '1e3']);
it('accepts zero only where asked, and never reads empty as zero (D-25)', function () {
    expect(Money::parseNonNegative('0')->piasters)->toBe(0)->and(Money::parseNonNegative('٥٬٠٠٠')->piasters)->toBe(500_000);
    foreach (['', '  ', '-1', 'abc'] as $bad) {
        expect(fn () => Money::parseNonNegative($bad))->toThrow(InvalidValue::class);
    }
});
it('formats and does arithmetic', function () {
    expect(Money::fromPiasters(2250000)->format())->toBe('22,500')
        ->and(Money::fromPiasters(1950)->format())->toBe('19.50')
        ->and(Money::fromPiasters(-10000)->format())->toBe('-100')
        ->and(Money::fromPiasters(100)->minus(Money::fromPiasters(250))->isNegative())->toBeTrue()
        ->and(Money::zero()->plus(Money::fromPiasters(5))->piasters)->toBe(5);
});

it('refuses amounts too large to calculate with exactly', function (string $in) {
    expect(fn () => Money::parsePositive($in))->toThrow(InvalidValue::class);
})->with(['1000000000', '1,000,000,000', str_repeat('9', 40)]);

it('accepts the largest supported amount, ignoring leading zeros', function () {
    expect(Money::parsePositive('999999999.99')->piasters)->toBe(99_999_999_999)
        ->and(Money::parsePositive('0000000000005')->piasters)->toBe(500);
});

it('accepts pasted and Arabic-typed amounts', function (string $in, int $p) {
    expect(Money::parsePositive($in)->piasters)->toBe($p);
})->with([["\u{200F}5000\u{200E}", 500_000], ["\u{FEFF}5,000", 500_000], ["\u{00A0}٥،٠٠٠ ", 500_000], ['٢٢٬٥٠٠٫٥٠', 2_250_050]]);
it('still refuses an Arabic comma that is not a thousands separator', function () {
    expect(fn () => Money::parsePositive('197،5'))->toThrow(InvalidValue::class);
});

it('adds up amounts and keeps only what is above zero', function () {
    expect(Money::sum([])->piasters)->toBe(0)
        ->and(Money::sum([Money::fromPiasters(250), Money::fromPiasters(-100)])->piasters)->toBe(150)
        ->and(Money::fromPiasters(-1)->positivePart()->piasters)->toBe(0)
        ->and(Money::fromPiasters(7)->positivePart()->piasters)->toBe(7)
        ->and(Money::fromPiasters(7)->negated()->piasters)->toBe(-7)
        ->and(Money::fromPiasters(7)->exceeds(Money::fromPiasters(7)))->toBeFalse()
        ->and(Money::fromPiasters(8)->exceeds(Money::fromPiasters(7)))->toBeTrue();
});
