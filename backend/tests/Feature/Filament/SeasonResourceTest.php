<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Seasons\SeasonStatus;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\CowsRelationManager;
use App\Filament\Resources\Farms\Pages\ListFarms;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use App\Filament\Resources\Reservations\Pages\CreateReservation;
use App\Filament\Resources\Reservations\Pages\ListReservations;
use App\Filament\Resources\Seasons\Pages\CreateSeason;
use App\Filament\Resources\Seasons\Pages\ListSeasons;
use App\Filament\Resources\Seasons\Pages\ViewSeason;
use App\Support\Money;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

it('creates a season through the service', function () {
    $this->actingAs(user());
    livewire(CreateSeason::class)->fillForm(['name' => 'موسم 2027', 'year' => 2027])->call('create')->assertHasNoFormErrors();
    expect(Season::sole()->is_current)->toBeTrue()->and(AuditLog::where('action', 'season.created')->count())->toBe(1);
});
it('corrects the selling price and the slaughtering fee with a reason via table actions', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    livewire(ListSeasons::class)->callAction(TestAction::make('setSellingPrice')->table($s), data: ['price' => '210', 'reason' => 'السوق']);
    livewire(ListSeasons::class)->callAction(TestAction::make('setSlaughterFee')->table($s), data: ['fee' => '5,500', 'reason' => 'الجزار زود']);
    expect($s->fresh())->selling_price_per_kg->piasters->toBe(21000)->slaughter_fee_per_cow->piasters->toBe(550_000);
});
it('accepts a typed zero fee but never an empty one (Review Focus 8, AC-48)', function () {
    $this->actingAs(user());
    $s = season();
    livewire(ListSeasons::class)->callAction(TestAction::make('setSlaughterFee')->table($s), data: ['fee' => ''])->assertHasActionErrors(['fee']);
    expect($s->fresh()->slaughter_fee_per_cow)->toBeNull();
    livewire(ListSeasons::class)->callAction(TestAction::make('setSlaughterFee')->table($s), data: ['fee' => '0'])->assertHasNoActionErrors();
    expect($s->fresh()->slaughter_fee_per_cow->isZero())->toBeTrue();
});
it('refuses a second season for a year on the field, also in Arabic digits', function () {
    $this->actingAs(user());
    season(2027);
    livewire(CreateSeason::class)->fillForm(['name' => 'مكرر', 'year' => '٢٠٢٧'])->call('create')->assertHasFormErrors(['year']);
    livewire(CreateSeason::class)->fillForm(['name' => 'جديد', 'year' => '٢٠٢٨'])->call('create')->assertHasNoFormErrors();
    livewire(CreateSeason::class)->fillForm(['name' => 'بعيد', 'year' => '20299'])->call('create')->assertHasFormErrors(['year']);
    expect(Season::orderBy('year')->pluck('year')->all())->toBe([2027, 2028]);
});
it('shows who is affected before a price is saved (D-06)', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    $g = group($s);
    addMembers($g, [$r]);
    assignCow($g, cow(farmOrder($s), '450'));
    livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSellingPrice')->fillForm(['price' => '220'])
        ->assertMountedActionModalSee([$r->reference, 'من 23,750 ج.م إلى 26,000 ج.م']);
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(20000);
});
it('refuses to overwrite a price that changed after the window was opened', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200');
    $page = livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSellingPrice')->fillForm(['price' => '210', 'reason' => 'السوق']);
    app(SeasonService::class)->setSellingPrice(actor(), $s, Money::parsePositive('230'), 'شخص آخر', $s->version);
    $page->callMountedAction()->assertNotified(__('domain.stale_version'));
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(23000);
});
it('shows a wrong amount on its field', function () {
    $this->actingAs(user());
    $s = season();
    livewire(ViewSeason::class, ['record' => $s->id])->callAction('setSellingPrice', data: ['price' => '0'])->assertHasActionErrors(['price'])
        ->fillForm(['price' => 'abc'])->callMountedAction()->assertHasActionErrors(['price'])
        ->fillForm(['price' => '٢٠٠'])->callMountedAction()->assertHasNoActionErrors();
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(20000);
});
it('clears a price, switches, closes and reopens a season, each with its own action', function () {
    $this->actingAs(user());
    $s = season(2027, priceEgp: '200', feeEgp: '0');
    $next = season(2028);
    $page = livewire(ViewSeason::class, ['record' => $s->id]);
    $page->assertSee('0 (مجانًا)')
        ->callAction('clearSellingPrice', data: ['reason' => ''])->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'خطأ إدخال'])->callMountedAction()->assertHasNoActionErrors()
        ->callAction('clearSlaughterFee', data: ['reason' => 'خطأ إدخال'])->assertHasNoActionErrors()
        ->assertActionHidden('clearSellingPrice')->assertActionHidden('clearSlaughterFee')
        ->callAction('closeSeason', data: ['reason' => 'انتهى'])->assertHasNoActionErrors()
        ->assertActionHidden('setSellingPrice')->assertActionHidden('closeSeason')
        ->callAction('reopenSeason', data: ['reason' => 'تصحيح'])->assertHasNoActionErrors()
        ->assertActionVisible('setSellingPrice');
    livewire(ViewSeason::class, ['record' => $next->id])->callAction('setCurrent')->assertActionHidden('setCurrent');
    expect($s->fresh())->selling_price_per_kg->toBeNull()->slaughter_fee_per_cow->toBeNull()->is_current->toBeFalse()->status->toBe(SeasonStatus::Open)
        ->and($next->fresh()->is_current)->toBeTrue();
});
it('still shows the current season in the lists after it is closed, but books nothing in it', function () {
    $this->actingAs(user());
    $old = season(2026);
    $s = season(2027);
    $now = app(SeasonService::class)->setCurrent(actor(), $s);
    [$a, $b] = [reservation($old, customer()), reservation($s, customer('01012345678'))];
    farmPrice($s, farm(), '197');
    app(SeasonService::class)->close(actor(), $now, 'انتهى');
    livewire(ListReservations::class)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
    livewire(ListFarms::class)->assertSee('197 ج.م');
    livewire(CreateReservation::class)->assertFormSet(['season_id' => null]);
});

it('shows remaining and overpaid in the price windows', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, 1, '197');
    $c = cow($o, '450');
    [$r, $unpaid] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود علي'))];
    seat($s, [$r, $unpaid], $c);
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);

    livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSlaughterFee')->fillForm(['fee' => '6000'])
        ->assertMountedActionModalSee('المتبقي من 13,750 ج.م إلى 14,000 ج.م');
    livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSlaughterFee')->fillForm(['fee' => '0'])
        ->assertMountedActionModalSee('المتبقي من 13,750 ج.م إلى 12,500 ج.م');
    livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSellingPrice')->fillForm(['price' => '50'])
        ->assertMountedActionModalSee('مدفوع بالزيادة 3,125 ج.م');                          // 5,625 + 1,250 − 10,000
    livewire(ViewFarm::class, ['record' => $o->farm_id])->mountAction('setSeasonPrice')->fillForm(['season_id' => $s->id, 'price' => '195'])
        ->assertMountedActionModalSee([$o->reference, 'مدفوع بالزيادة 900 ج.م']);
    livewire(CowsRelationManager::class, ['ownerRecord' => $o, 'pageClass' => ViewFarmOrder::class])
        ->mountAction(TestAction::make('recordWeight')->table($c))->fillForm(['weight' => '460'])
        ->assertMountedActionModalSee([$o->reference, 'المتبقي من 0 ج.م إلى 1,970 ج.م']);
});

it('calculates a preview once, not once for each part of the window', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200', feeEgp: '5000');
    seat($s, [reservation($s, customer())]);
    $page = livewire(ViewSeason::class, ['record' => $s->id])->mountAction('setSlaughterFee');

    DB::enableQueryLog();
    $page->set('mountedActions.0.data.fee', '6000')->assertMountedActionModalSee('ما سيتغير (1)');

    expect(collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'payment_allocations')))->toHaveCount(1);
});

it('shows the season review in the close window', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200');
    $r = reservation($s, customer());
    seat($s, [$r]);
    pay($r->customer, $s, '500');

    livewire(ViewSeason::class, ['record' => $s->id])->mountAction('closeSeason')
        ->assertMountedActionModalSee(['ما لم يكتمل بعد', 'رسوم الذبح لم تُحدد', 'حجوزات مبلغها غير محدد: 1', 'رصيد للعملاء: 500 ج.م', 'مزارع سعرها غير محدد: 1'])
        ->assertMountedActionModalDontSee('المتبقي على العملاء')
        ->fillForm(['reason' => 'انتهى'])->callMountedAction()->assertHasNoActionErrors();
    expect($s->fresh()->isOpen())->toBeFalse();

    $empty = season(2028, '200', '0');
    livewire(ViewSeason::class, ['record' => $empty->id])->mountAction('closeSeason')->assertMountedActionModalSee('لا يوجد شيء غير مكتمل.');
});
