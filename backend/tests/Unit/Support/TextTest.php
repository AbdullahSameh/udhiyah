<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;
use App\Support\Text;

it('trims text and turns blank into null', function (?string $in, ?string $out) {
    expect(Text::optional($in, 'notes', 20))->toBe($out);
})->with([[null, null], ['', null], ["  \u{00A0} ", null], ["\u{200F}\u{200E}", null], ['  محمد أحمد ', 'محمد أحمد'], ["a\0b", 'ab']]);

it('keeps line breaks and joiners inside the text', fn () => expect(Text::optional("سطر\nسطر \u{200C}", 'notes', 20))->toBe("سطر\nسطر"));

it('refuses a blank required value and one that is too long, counting letters', function () {
    $code = function (Closure $fn): string {
        try {
            $fn();
        } catch (InvalidValue $e) {
            return $e->errorCode();
        }

        return 'none';
    };

    expect($code(fn () => Text::required(" \u{200F} ", 'name', 5)))->toBe('blank_value')
        ->and($code(fn () => Text::required('محمد أ', 'name', 5)))->toBe('text_too_long')
        ->and($code(fn () => Text::optional('محمد أ', 'name', 5)))->toBe('text_too_long')
        ->and(Text::required('محمود', 'name', 5))->toBe('محمود');
});
