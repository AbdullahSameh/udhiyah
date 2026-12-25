<?php

declare(strict_types=1);

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmSeasonPrice;
use App\Filament\Resources\Farms\Pages\CreateFarm;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

it('sets a farm season price from the farm page and requires a reason to correct it', function () {
    $this->actingAs(user());
    $s = season();
    $f = farm();
    $page = fn () => livewire(ViewFarm::class, ['record' => $f->id]);
    $page()->callAction('setSeasonPrice', data: ['season_id' => $s->id, 'price' => '197'])->assertHasNoActionErrors();
    $page()->callAction('setSeasonPrice', data: ['season_id' => $s->id, 'price' => '198', 'reason' => ''])->assertHasActionErrors(['reason']);
    expect(FarmSeasonPrice::sole()->purchase_price_per_kg->piasters)->toBe(19700);
});
it('creates a farm with a new owner', function () {
    $this->actingAs(user());
    livewire(CreateFarm::class)
        ->callAction(TestAction::make('createOption')->schemaComponent('farm_owner_id'), data: ['name' => 'صاحب المزرعة', 'phone' => '٠١٠١٢٣٤٥٦٧٨'])
        ->fillForm(['name' => 'مزرعة النور'])->call('create')->assertHasNoFormErrors();
    expect(Farm::sole())->name->toBe('مزرعة النور')->owner->name->toBe('صاحب المزرعة');
});
it('uses the version of the season that is chosen, and shows the orders it changes', function () {
    $this->actingAs(user());
    $old = season(2027);
    $s = season(2028);
    $f = farm();
    farmPrice($old, $f, '197');
    $o = farmOrder($s, count: 1, priceEgp: '198');
    cow($o, '450');
    farmPrice($s, $f, '199', 'x');                                       // versions now differ: 2 and 3
    livewire(ViewFarm::class, ['record' => $f->id])->mountAction('setSeasonPrice')
        ->fillForm(['season_id' => $s->id])->fillForm(['price' => '200', 'reason' => 'اتفاق جديد'])
        ->assertMountedActionModalSee([$o->reference, 'من 89,550 ج.م إلى 90,000 ج.م'])
        ->callMountedAction()->assertHasNoActionErrors();
    expect(FarmSeasonPrice::forFarm($s->id, $f->id)->purchase_price_per_kg->piasters)->toBe(20000)
        ->and(FarmSeasonPrice::forFarm($old->id, $f->id)->purchase_price_per_kg->piasters)->toBe(19700);
    livewire(ViewFarm::class, ['record' => $f->id])->callAction('clearSeasonPrice', data: ['season_id' => $s->id, 'reason' => 'اتلغى'])->assertHasNoActionErrors();
    expect(FarmSeasonPrice::forFarm($s->id, $f->id)->purchase_price_per_kg)->toBeNull();
});
