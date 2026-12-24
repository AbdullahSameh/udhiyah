<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;

it('explains every invalid value in both languages', function (InvalidValue $e, string $code) {
    expect($e->errorCode())->toBe($code);

    app()->setLocale('ar');
    $ar = $e->userMessage();
    app()->setLocale('en');
    $en = $e->userMessage();

    expect($ar)->toMatch('/\p{Arabic}/u')->and($en)->not->toBe($ar)->not->toContain('domain.');
})->with([
    [fn () => InvalidValue::money('abc'), 'invalid_money'],
    [fn () => InvalidValue::share('9/8'), 'invalid_share'],
    [fn () => InvalidValue::weight('-1'), 'invalid_weight'],
    [fn () => InvalidValue::blank('name'), 'blank_value'],
]);

it('shows the rejected value', function () {
    app()->setLocale('en');
    expect(InvalidValue::money('12x')->userMessage())->toContain('12x');
});
