<?php

declare(strict_types=1);

use App\Support\Digits;

it('converts Arabic-Indic and Persian digits and separators', function () {
    expect(Digits::toAscii('٠١٢٣٤٥٦٧٨٩'))->toBe('0123456789')
        ->and(Digits::toAscii('۰۱۲۳۴۵۶۷۸۹'))->toBe('0123456789')
        ->and(Digits::toAscii('٤٥٠٫٥'))->toBe('450.5')
        ->and(Digits::toAscii('٥٬٠٠٠'))->toBe('5,000')
        ->and(Digits::toAscii('أحمد 011'))->toBe('أحمد 011');
});
