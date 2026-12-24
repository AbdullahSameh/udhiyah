<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;
use App\Support\WeightKg;

it('parses weights to centi-kg', fn (string $in, int $c) => expect(WeightKg::parse($in)->centiKg)->toBe($c))
    ->with([['450', 45000], ['450.5', 45050], ['٤٥٠٫٢٥', 45025], ['2000', 200000], ['0.01', 1]]);
it('rejects bad weights (A-1)', fn (string $in) => expect(fn () => WeightKg::parse($in))->toThrow(InvalidValue::class))
    ->with(['', '0', '-1', '450.123', '2000.01', 'abc']);
it('round-trips decimal strings', fn () => expect(WeightKg::fromDecimalString('450.50')->toDecimalString())->toBe('450.50'));
it('accepts pasted weights with invisible marks', fn () => expect(WeightKg::parse("\u{200F}٤٥٠٫٥\u{200E}")->centiKg)->toBe(45050));
