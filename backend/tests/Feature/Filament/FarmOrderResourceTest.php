<?php

declare(strict_types=1);

use App\Domain\Farms\FarmOrder;
use App\Filament\Resources\FarmOrders\Pages\CreateFarmOrder;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\CowsRelationManager;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

it('registers a cow from the farm order page', function () {
    $this->actingAs(user());
    $o = farmOrder(season(), count: 1);
    livewire(ViewFarmOrder::class, ['record' => $o->id])->callAction('registerCow', data: ['tag' => 'A-1', 'weight' => '450']);
    expect($o->cows()->sole()->weight_kg->centiKg)->toBe(45000);
});
it('creates an order from a number of cows only', function () {
    $this->actingAs(user());
    $s = season();
    livewire(CreateFarmOrder::class)->fillForm(['farm_id' => farm()->id, 'agreed_count' => '١٠'])->call('create')->assertHasNoFormErrors();
    expect(FarmOrder::sole())->agreed_count->toBe(10)->season_id->toBe($s->id);
});
it('amends the count and plans installments', function () {
    $this->actingAs(user());
    $o = farmOrder(season(), count: 2);
    cow($o);
    livewire(ViewFarmOrder::class, ['record' => $o->id])
        ->callAction('amendCount', data: ['new_count' => '0', 'reason' => 'اتلغى'])->assertHasActionErrors(['new_count'])
        ->fillForm(['new_count' => '3'])->callMountedAction()->assertHasNoActionErrors()
        ->callAction('addInstallment', data: ['due_on' => '2027-03-01', 'planned_amount' => '50,000'])->assertHasNoActionErrors()
        ->callAction('addInstallment', data: ['planned_amount' => '0'])->assertHasActionErrors(['planned_amount']);
    expect($o->fresh()->agreed_count)->toBe(3)->and($o->installments()->sole())->planned_amount->piasters->toBe(5_000_000)->due_on->toDateString()->toBe('2027-03-01');
});
it('tags, weighs with a preview, and removes a cow', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, priceEgp: '197');
    [$c, $spare] = [cow($o, '450'), cow($o)];
    $g = group($s);
    addMembers($g, [$r = reservation($s, customer())]);
    assignCow($g, $c);
    $cows = fn () => livewire(CowsRelationManager::class, ['ownerRecord' => $o, 'pageClass' => ViewFarmOrder::class]);
    $cows()->callAction(TestAction::make('setTag')->table($c), data: ['tag' => 'A-١'])->assertHasNoActionErrors()
        ->callAction(TestAction::make('setTag')->table($spare), data: ['tag' => 'A-1'])->assertHasActionErrors(['tag']);
    $cows()->mountAction(TestAction::make('recordWeight')->table($c))->fillForm(['weight' => '460'])
        ->assertMountedActionModalSee([$r->reference, 'من 23,750 ج.م إلى 24,250 ج.م'])
        ->callMountedAction()->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'إعادة وزن'])->callMountedAction()->assertHasNoActionErrors();
    expect($c->fresh())->tag->toBe('A-1')->weight_kg->centiKg->toBe(46000);
    $cows()->callAction(TestAction::make('clearWeight')->table($c), data: ['reason' => 'غلط'])->assertHasNoActionErrors()
        ->callAction(TestAction::make('removeCow')->table($c), data: ['reason' => 'نفقت'])->assertNotified(__('domain.cow_has_active_assignment'));
    $cows()->callAction(TestAction::make('removeCow')->table($spare), data: ['reason' => 'مريضة'])->assertHasNoActionErrors();
    expect($c->fresh())->weight_kg->toBeNull()->removed_at->toBeNull()->and($spare->fresh()->removed_reason)->toBe('مريضة');
});
