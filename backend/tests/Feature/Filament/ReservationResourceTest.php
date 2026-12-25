<?php

declare(strict_types=1);

use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Filament\Resources\Reservations\Pages\CreateReservation;
use App\Filament\Resources\Reservations\Pages\ListReservations;
use App\Filament\Resources\Reservations\Pages\ViewReservation;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

it('names the missing slaughtering fee instead of quoting a total (AC-40, Review Focus 6)', function () {
    $this->actingAs(user());
    $s = season(priceEgp: '200');
    $r = reservation($s, customer());
    $g = group($s);
    addMembers($g, [$r]);
    assignCow($g, cow(farmOrder($s), '450'));
    livewire(ViewReservation::class, ['record' => $r->id])->assertSee('22,500')->assertSee('رسوم الذبح لم تُحدد بعد')->assertSee('غير محدد');
});
it('shows the same screen in English to a user who chose it (D-31, AC-55)', function () {
    $this->actingAs(user());
    app()->setLocale('en');
    $s = season(priceEgp: '200');
    $r = reservation($s, customer());
    $g = group($s);
    addMembers($g, [$r]);
    assignCow($g, cow(farmOrder($s), '450'));
    livewire(ViewReservation::class, ['record' => $r->id])->assertSee('22,500')->assertSee('Slaughtering fee not set yet')->assertDontSee('رسوم الذبح');
});
it('cancels a reservation only with a reason', function () {
    $this->actingAs(user());
    $r = reservation(season(), customer());
    livewire(ListReservations::class)->callAction(TestAction::make('cancel')->table($r), data: ['reason' => ''])->assertHasActionErrors(['reason']);
    expect($r->fresh()->status)->toBe(ReservationStatus::Active);
});
it('books for a customer, also one created on the spot', function () {
    $this->actingAs(user());
    $s = season();
    livewire(CreateReservation::class)->assertFormSet(['season_id' => $s->id])
        ->callAction(TestAction::make('createOption')->schemaComponent('customer_id'), data: ['name' => 'محمود', 'phone' => '0101234'])->assertHasActionErrors(['phone'])
        ->fillForm(['name' => 'محمود', 'phone' => '010 1234 5678'])->callMountedAction()->assertHasNoActionErrors()
        ->fillForm(['share' => '2/7', 'beneficiary_name' => 'والد محمود'])->call('create')->assertHasNoFormErrors();
    expect(Reservation::sole())->share_units->toBe(120)->beneficiary_name->toBe('والد محمود')->customer->name->toBe('محمود')->season_id->toBe($s->id);
});
it('changes a share with a reason, and says when the group has no room', function () {
    $this->actingAs(user());
    $s = season();
    $g = group($s);
    [$a, $b] = [reservation($s, customer(), '1/2'), reservation($s, customer('01012345678'), '1/2')];
    addMembers($g, [$a, $b]);
    livewire(ViewReservation::class, ['record' => $a->id])
        ->callAction('changeShare', data: ['share' => '3/4', 'reason' => 'طلب العميل'])->assertHasActionErrors(['share'])
        ->fillForm(['share' => '1/4'])->callMountedAction()->assertHasNoActionErrors()->assertSee('1/4');
    expect($a->fresh()->share_units)->toBe(105);
});
it('finds a reservation by its reference, customer name or phone', function () {
    $this->actingAs(user());
    $s = season();
    $a = reservation($s, customer('01112345678', 'أحمد محمد'));
    $b = reservation($s, customer('01012345678', 'محمود علي'));
    foreach ([strtolower($a->reference), 'احمد', '٠١١١٢٣٤٥٦٧٨'] as $term) {
        livewire(ListReservations::class)->searchTable($term)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
    }
});
it('says what each button of a window does, so closing it cannot be mistaken for cancelling the reservation', function () {
    $this->actingAs(user());
    $r = reservation(season(), customer());
    $page = livewire(ViewReservation::class, ['record' => $r->id])->assertSee("عرض \u{2068}{$r->reference}")->mountAction('cancel');
    $action = $page->instance()->getMountedAction();
    expect($action->getModalSubmitActionLabel())->toBe('إلغاء الحجز')->and($action->getModalCancelActionLabel())->toBe('رجوع');
});
