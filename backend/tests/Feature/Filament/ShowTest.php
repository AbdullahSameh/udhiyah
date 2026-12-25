<?php

declare(strict_types=1);

use App\Filament\Support\Show;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;

it('keeps mixed Arabic and English parts in order, and skips empty ones', function () {
    app()->setLocale('ar');
    // U+2068 and U+2069 keep the direction of one part away from the next.
    expect(Show::join('COW-0001', null, '', Show::weight(WeightKg::parse('450'))))->toBe("\u{2068}COW-0001\u{2069} · \u{2068}450.00 كجم\u{2069}")
        ->and(Show::outOf(3, 7))->toBe('3 من 7');
});
it('never shows an unknown value as zero, and names a free fee', function () {
    app()->setLocale('ar');
    expect(Show::money(null))->toBe('لم يُحدد بعد')->and(Show::fee(null))->toBe('لم تُحدد بعد')->and(Show::weight(null))->toBe('لم تُوزن بعد')
        ->and(Show::fee(Money::fromPiasters(0)))->toBe('0 (مجانًا)')->and(Show::money(Money::fromPiasters(0)))->toBe('0 ج.م')
        ->and(Show::money(Money::fromPiasters(-100)))->toBe("\u{200E}-1 ج.م");
});
it('writes what is left of a cow as the simplest fraction', function () {
    app()->setLocale('ar');
    expect(array_map(Show::units(...), [0, 420, 105, 25, 180]))->toBe(['لا شيء', 'بقرة كاملة', '1/4', '5/84', '3/7'])
        ->and(Show::share(ShareFraction::parse('1/1')))->toBe('بقرة كاملة');
});
