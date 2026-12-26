<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;
use App\Telegram\Conversation\DateReader;
use Carbon\CarbonImmutable;

it('reads a date day first (A-30)', function (string $text, bool $future, string $date) {
    expect(DateReader::read($text, CarbonImmutable::parse('2027-03-10'), $future))->toBe($date);
})->with([
    ['1/5/2027', false, '2027-05-01'],
    ['2027-05-01', false, '2027-05-01'],
    ['٩/٣', false, '2027-03-09'],
    ['10/3', false, '2027-03-10'],
    ['11/3', false, '2026-03-11'],
    ['11/3', true, '2027-03-11'],
    ['9/3', true, '2028-03-09'],
    ['29/2', false, '2024-02-29'],
    ['1-5-2027', false, '2027-05-01'],
]);

it('refuses what is no date', function (string $text) {
    DateReader::read($text, CarbonImmutable::parse('2027-03-10'), false);
})->with(['31/2/2027', '5/13', 'أمس', '', '1/5/27'])->throws(InvalidValue::class);
