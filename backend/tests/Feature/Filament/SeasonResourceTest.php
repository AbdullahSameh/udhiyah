<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Seasons\SeasonStatus;
use App\Filament\Resources\Farms\Pages\ListFarms;
use App\Filament\Resources\Reservations\Pages\CreateReservation;
use App\Filament\Resources\Reservations\Pages\ListReservations;
use App\Filament\Resources\Seasons\Pages\CreateSeason;
use App\Filament\Resources\Seasons\Pages\ListSeasons;
use App\Filament\Resources\Seasons\Pages\ViewSeason;
use App\Support\Money;
use Filament\Actions\Testing\TestAction;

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
    expect(Season::pluck('year')->all())->toBe([2027, 2028]);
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
