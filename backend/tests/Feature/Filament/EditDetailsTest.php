<?php

declare(strict_types=1);

use App\Domain\Farms\FarmService;
use App\Domain\Seasons\SeasonService;
use App\Filament\Resources\CowGroups\Pages\ViewCowGroup;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\InstallmentsRelationManager;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use App\Filament\Resources\Reservations\Pages\ViewReservation;
use App\Filament\Resources\Seasons\Pages\ViewSeason;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(fn () => $this->actingAs(user()));

it('edits the details on every page', function (string $page, Closure $make, array $filled, array $typed) {
    $record = $make(season());
    livewire($page, ['record' => $record->id])->mountAction('editDetails')->assertActionDataSet($filled)
        ->fillForm($typed)->callMountedAction()->assertHasNoActionErrors()->assertSee(array_values($typed));

    expect($record->fresh())->toMatchArray($typed);
})->with([
    'season' => [ViewSeason::class, fn ($s) => $s, ['name' => 'موسم 2027'], ['name' => 'موسم الأضحى']],
    'customer' => [ViewCustomer::class, fn ($s) => customer(), ['notes' => null], ['notes' => 'يتصل مساء']],
    'reservation' => [ViewReservation::class, fn ($s) => reservation($s, customer(), beneficiary: 'والده'), ['beneficiary_name' => 'والده'], ['beneficiary_name' => 'والدته', 'notes' => 'يستلم بنفسه']],
    'farm' => [ViewFarm::class, fn ($s) => farm(), ['name' => 'مزرعة الخير'], ['name' => 'مزرعة النور', 'location' => 'الفيوم', 'notes' => 'ملاحظة']],
    'farm order' => [ViewFarmOrder::class, fn ($s) => farmOrder($s), ['notes' => null], ['notes' => 'التسليم صباحا']],
    'group' => [ViewCowGroup::class, fn ($s) => group($s), ['notes' => null], ['notes' => 'الذبح أول يوم']],
]);

it('shows an end date before the start date on its field', function () {
    livewire(ViewSeason::class, ['record' => season()->id])
        ->callAction('editDetails', data: ['starts_on' => '2027-05-20', 'ends_on' => '2027-05-01'])->assertHasActionErrors(['ends_on']);
});

it('edits the owner on the page of the farm', function () {
    $f = farm();
    livewire(ViewFarm::class, ['record' => $f->id])->mountAction('editOwner')->assertActionDataSet(['name' => 'صاحب مزرعة الخير'])
        ->fillForm(['name' => 'الحاج سيد', 'phone' => '01000000000'])->callMountedAction()->assertHasNoActionErrors()->assertSee(['الحاج سيد', '01000000000']);
});

it('edits and removes a planned installment', function () {
    $s = season();
    $o = farmOrder($s);
    $svc = app(FarmService::class);
    [$i, $paid] = [$svc->addInstallment(actor(), $o, CarbonImmutable::parse('2027-03-01'), egp('500')), $svc->addInstallment(actor(), $o)];
    payFarm($o->farm, $s, '100', [[$paid, '100']]);
    $table = fn () => livewire(InstallmentsRelationManager::class, ['ownerRecord' => $o, 'pageClass' => ViewFarmOrder::class]);

    $table()->mountAction(TestAction::make('editInstallment')->table($i))->assertActionDataSet(['due_on' => '2027-03-01', 'planned_amount' => '500'])
        ->fillForm(['planned_amount' => '0'])->callMountedAction()->assertHasActionErrors(['planned_amount'])
        ->fillForm(['planned_amount' => '700'])->callMountedAction()->assertHasNoActionErrors()->assertSee('700 ج.م');
    $table()->callAction(TestAction::make('removeInstallment')->table($i))->assertCanNotSeeTableRecords([$i]);
    $table()->callAction(TestAction::make('removeInstallment')->table($paid))->assertNotified(__('domain.installment_has_payments'))->assertCanSeeTableRecords([$paid]);
});

it('offers no edit in a closed season', function () {
    $s = season();
    [$r, $o, $g] = [reservation($s, customer()), farmOrder($s), group($s)];
    $i = app(FarmService::class)->addInstallment(actor(), $o);
    app(SeasonService::class)->close(actor(), $s, 'انتهى');

    foreach ([[ViewSeason::class, $s], [ViewReservation::class, $r], [ViewFarmOrder::class, $o], [ViewCowGroup::class, $g]] as [$page, $record]) {
        livewire($page, ['record' => $record->id])->assertActionHidden('editDetails');
    }
    livewire(InstallmentsRelationManager::class, ['ownerRecord' => $o, 'pageClass' => ViewFarmOrder::class])
        ->assertActionHidden(TestAction::make('editInstallment')->table($i))->assertActionHidden(TestAction::make('removeInstallment')->table($i));
    livewire(ViewFarm::class, ['record' => $o->farm_id])->assertActionVisible('editDetails');
});
