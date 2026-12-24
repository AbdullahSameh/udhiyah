<?php

declare(strict_types=1);

use App\Support\Exceptions\InvalidValue;
use App\Support\ShareFraction;

it('reduces and converts to 1/420 units', function (int $n, int $d, string $s, int $u) {
    $f = ShareFraction::of($n, $d);
    expect((string) $f)->toBe($s)->and($f->units())->toBe($u);
})->with([[1, 1, '1/1', 420], [2, 4, '1/2', 210], [1, 4, '1/4', 105], [3, 4, '3/4', 315], [1, 7, '1/7', 60], [3, 7, '3/7', 180], [2, 5, '2/5', 168], [2, 8, '1/4', 105], [2, 3, '2/3', 280]]);
it('rejects invalid shares (D-01)', fn (int $n, int $d) => expect(fn () => ShareFraction::of($n, $d))->toThrow(InvalidValue::class))
    ->with([[0, 4], [1, 0], [5, 4], [1, 8], [3, 8], [-1, 4], [2, 1]]);
it('parses text', fn (string $in, string $out) => expect((string) ShareFraction::parse($in))->toBe($out))
    ->with([['1/4', '1/4'], ['١/٤', '1/4'], [' 3 / 7 ', '3/7'], ['1', '1/1']]);
it('rebuilds from units', function () {
    expect((string) ShareFraction::fromUnits(105))->toBe('1/4');
    foreach ([59, 100, 421, 0] as $bad) {
        expect(fn () => ShareFraction::fromUnits($bad))->toThrow(InvalidValue::class);
    }
});
it('lists the 18 valid shares, largest first', function () {
    $all = array_map('strval', ShareFraction::allValid());
    expect($all)->toHaveCount(18)->and($all[0])->toBe('1/1')->and(end($all))->toBe('1/7')->and($all)->toContain('5/6', '2/5');
});
it('accepts pasted shares with invisible marks', fn () => expect((string) ShareFraction::parse("\u{200F}١/٤\u{200E}"))->toBe('1/4'));
