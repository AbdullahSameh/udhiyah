<?php

declare(strict_types=1);

use App\Support\Casts\MoneyCast;
use App\Support\Casts\WeightKgCast;
use App\Support\Money;
use App\Support\WeightKg;
use Illuminate\Database\Eloquent\Model;

it('casts money and weight both ways, passing null through', function () {
    $m = new class extends Model {};
    expect((new MoneyCast)->get($m, 'p', 20000, [])->piasters)->toBe(20000)
        ->and((new MoneyCast)->set($m, 'p', Money::fromPiasters(19725), []))->toBe(19725)
        ->and((new MoneyCast)->get($m, 'p', null, []))->toBeNull()
        ->and((new MoneyCast)->get($m, 'p', 0, [])->isZero())->toBeTrue()          // 0 is a value, not null
        ->and((new WeightKgCast)->get($m, 'w', '450.50', [])->centiKg)->toBe(45050)
        ->and((new WeightKgCast)->set($m, 'w', WeightKg::parse('450.5'), []))->toBe('450.50');
});
it('gives forms and arrays plain values, never objects', function () {
    $m = new class extends Model
    {
        protected $casts = ['price' => MoneyCast::class, 'fee' => MoneyCast::class, 'weight' => WeightKgCast::class];
    };
    $m->forceFill(['price' => Money::fromPiasters(19725), 'fee' => null, 'weight' => WeightKg::parse('450.5')]);
    expect($m->attributesToArray())->toBe(['price' => 19725, 'fee' => null, 'weight' => '450.50']);
});
