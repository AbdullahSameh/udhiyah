<?php

declare(strict_types=1);

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\TransactionType;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\InstallmentsRelationManager;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use App\Filament\Resources\Reservations\Pages\ListReservations;
use App\Filament\Resources\Reservations\Pages\ViewReservation;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake('receipts');
    $this->actingAs(user());
});

/** A quarter of a cow of 450 kg at 200, with a fee of 5,000: 22,500 + 1,250 = 23,750. */
function finalReservation(Season $s, string $phone = '01112345678', string $name = 'أحمد محمد'): Reservation
{
    $r = reservation($s, customer($phone, $name));
    seat($s, [$r]);

    return $r;
}

function viewRes(Reservation $r): Testable
{
    return livewire(ViewReservation::class, ['record' => $r->id]);
}

function viewOrder(FarmOrder $o): Testable
{
    return livewire(ViewFarmOrder::class, ['record' => $o->id]);
}

/** @return array<string, mixed> */
function cash(string $egp): array
{
    return ['amount' => $egp, 'account_id' => account()->id, 'method' => 'cash'];
}

it('shows breakdown, paid and remaining on a reservation (AC-03)', function () {
    $r = finalReservation($s = season(priceEgp: '200', feeEgp: '5000'));
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    viewRes($r)->assertSeeInOrder(['22,500 ج.م', '1,250 ج.م', '23,750 ج.م', '10,000 ج.م', 'المتبقي 13,750 ج.م']);
});

it('shows only what is paid while something is missing (AC-01, AC-40)', function () {
    $r = reservation($s = season(), customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    viewRes($r)->assertSee('10,000 ج.م')->assertSee('المستحق النهائي غير محدد')->assertDontSee('المتبقي');
    livewire(ListReservations::class)->assertSee('10,000 ج.م')->assertSee('المستحق النهائي غير محدد');
});

it('says when a reservation is paid in full or too much', function () {
    $r = finalReservation($s = season(priceEgp: '200', feeEgp: '5000'));
    pay($r->customer, $s, '23,750', [[$r, '23,750']]);
    viewRes($r)->assertSee('مدفوع بالكامل');

    pay($r->customer, $s, '900', [[$r, '900']]);
    viewRes($r)->assertSee('مدفوع بالزيادة 900 ج.م');
});

it('records a payment on a reservation without typing the amount twice', function () {
    $r = reservation(season(), customer());
    viewRes($r)->mountAction('recordPayment')->assertActionDataSet(['customer_id' => $r->customer_id, 'season_id' => $r->season_id])
        ->fillForm(cash('5,000'))->callMountedAction()->assertHasNoActionErrors()->assertSee('5,000 ج.م');

    expect(balances()->reservationNetPaid($r)->piasters)->toBe(500_000);
});

it('puts the rest of a payment on the line without an amount', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    viewRes($a)->callAction('recordPayment', data: [...cash('5,000'), 'allocations' => [['reservation_id' => $b->id, 'amount' => '2,000'], ['reservation_id' => $a->id, 'amount' => null]]])
        ->assertHasNoActionErrors();
    expect(balances()->reservationNetPaid($a)->piasters)->toBe(300_000);

    viewRes($a)->callAction('recordPayment', data: [...cash('1,000'), 'allocations' => [['reservation_id' => $b->id, 'amount' => '1,000'], ['reservation_id' => $a->id, 'amount' => null]]])
        ->assertHasActionErrors(['allocations']);
    expect(FinancialTransaction::count())->toBe(1);
});

it('cancels, keeps 1,250 and refunds 8,750 from the panel (AC-51)', function () {
    $r = reservation($s = season(), customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    viewRes($r)->assertActionHidden('setKeptAmount')
        ->callAction('cancel', data: ['reason' => 'اعتذر'])->assertHasNoActionErrors()->assertSee('رصيد للعميل 10,000 ج.م')
        ->callAction('setKeptAmount', data: ['amount' => '10,001', 'reason' => 'مصاريف'])->assertHasActionErrors(['amount'])
        ->fillForm(['amount' => '1,250'])->callMountedAction()->assertHasNoActionErrors()->assertSee('1,250 ج.م')->assertSee('رصيد للعميل 8,750 ج.م')
        ->mountAction('refund')->assertActionDataSet(['amount' => '8,750'])
        ->fillForm([...cash('8,750'), 'purpose' => 'إلغاء الحجز'])->callMountedAction()->assertHasNoActionErrors()
        ->assertDontSee('رصيد للعميل')->assertActionHidden('refund')->assertActionHidden('moveMoney');

    expect(balances()->reservationNetPaid($r)->piasters)->toBe(125_000)->and(FinancialTransaction::where('type', TransactionType::CustomerRefund)->sole()->reason)->toBe('إلغاء الحجز');
});

it('shows the highest refund allowed when the amount is too large', function () {
    $r = reservation($s = season(), customer());
    pay($r->customer, $s, '3,000', [[$r, '3,000']]);

    viewRes($r)->callAction('refund', data: [...cash('3,001'), 'purpose' => 'x'])->assertHasActionErrors(['amount' => ['أكبر مبلغ يمكن رده هو 3,000 ج.م.']]);
});

it('moves money to another reservation', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    pay($a->customer, $s, '3,000', [[$a, '3,000']]);

    viewRes($a)->callAction('moveMoney', data: ['reservation_id' => $b->id, 'amount' => '4,000', 'reason' => 'x'])->assertHasActionErrors(['amount'])
        ->fillForm(['amount' => '1,000', 'reason' => 'طلب العميل'])->callMountedAction()->assertHasNoActionErrors();
    expect(balances()->reservationNetPaid($b)->piasters)->toBe(100_000)->and(balances()->reservationNetPaid($a)->piasters)->toBe(200_000);
});

it('moves the overpaid 900 to another order from the order page (AC-53)', function () {
    $s = season();
    [$a, $b, $other] = [farmOrder($s, 1, '100'), farmOrder($s, 2), farmOrder($s, farmName: 'مزرعة البركة')];
    cow($a, '10');
    payFarm($a->farm, $s, '1,900', [[$a, '1,900']]);

    viewOrder($a)->assertSee('مدفوع بالزيادة 900 ج.م')->mountAction('moveMoney')->assertActionDataSet(['amount' => '900'])
        ->fillForm(['farm_order_id' => $other->id, 'reason' => 'x'])->callMountedAction()->assertHasActionErrors(['farm_order_id'])
        ->fillForm(['farm_order_id' => $b->id])->callMountedAction()->assertHasNoActionErrors()->assertSee('مدفوع بالكامل');
    expect(balances()->farmOrderPaid($b)->piasters)->toBe(90_000);
});

it('pays a farm from its order and shows what is left of each installment', function () {
    $s = season();
    $o = farmOrder($s);
    $i = app(FarmService::class)->addInstallment(actor(), $o, null, egp('3,000'));

    viewOrder($o)->callAction('payFarm', data: cash('700'))->assertHasNoActionErrors()
        ->callAction('payFarm', data: [...cash('1,000'), 'allocations' => [['target' => "installment:{$i->id}", 'amount' => null]]])->assertHasNoActionErrors()
        ->assertSee('1,700 ج.م');
    livewire(InstallmentsRelationManager::class, ['ownerRecord' => $o, 'pageClass' => ViewFarmOrder::class])->assertSee(['3,000 ج.م', '1,000 ج.م', '2,000 ج.م']);
    expect(balances()->installmentPaid(FarmInstallment::sole())->piasters)->toBe(100_000);
});

it('shows overpaid and unallocated farm money on separate lines', function () {
    $s = season();
    $o = farmOrder($s, 1, '100');
    cow($o, '10');
    payFarm($o->farm, $s, '1,900', [[$o, '1,500']]);

    $page = livewire(ViewFarm::class, ['record' => $o->farm_id])->assertSee(['500 ج.م', '400 ج.م', 'مدفوع دون تحديد اتفاق']);
    $page->callAction('payFarm', data: [...cash('50'), 'season_id' => $s->id])->assertHasNoActionErrors()->assertSee('450 ج.م');
});

it('shows a customer\'s credit and refunds it', function () {
    $r = reservation($s = season(), $c = customer());
    pay($c, $s, '700', [[$r, '100']]);

    livewire(ViewCustomer::class, ['record' => $c->id])->assertSee('600 ج.م')->assertSee('مدفوع دون تحديد حجز')
        ->mountAction('refundCredit')->assertActionDataSet(['amount' => '600'])
        ->fillForm([...cash('601'), 'purpose' => 'x'])->callMountedAction()->assertHasActionErrors(['amount'])
        ->fillForm(['amount' => '600'])->callMountedAction()->assertHasNoActionErrors()->assertActionHidden('refundCredit')
        ->callAction('recordPayment', data: cash('50'))->assertHasNoActionErrors()->assertActionVisible('refundCredit');
    expect(balances()->customerCredit($c->id, $s->id)->piasters)->toBe(5_000)->and(balances()->reservationNetPaid($r)->piasters)->toBe(10_000);
});

it('filters reservations that are not fully paid', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    [$owes, $paid, $notFinal] = [finalReservation($s), finalReservation($s, '01012345678', 'محمود'), reservation($s, customer('01212345678', 'سعيد'))];
    pay($paid->customer, $s, '23,750', [[$paid, '23,750']]);

    livewire(ListReservations::class)->assertCanSeeTableRecords([$owes, $paid, $notFinal])
        ->filterTable('not_fully_paid')->assertCanSeeTableRecords([$owes])->assertCanNotSeeTableRecords([$paid, $notFinal])
        ->filterTable('season_id', null)->assertCanSeeTableRecords([$owes])->assertCanNotSeeTableRecords([$paid, $notFinal]);
});

it('lists 25 reservations without a query per row', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListReservations::class)->set('tableRecordsPerPage', 25);

        return count(DB::getQueryLog());
    };
    foreach (range(1, 25) as $i) {
        $r = finalReservation($s, sprintf('010123456%02d', $i), "عميل {$i}");
        pay($r->customer, $s, '100', [[$r, '100']]);
        if ($i === 2) {
            $few = $count();
        }
    }
    expect($count())->toBe($few);
});

it('lists the transactions of a reservation, order, customer and farm', function () {
    $s = season();
    [$r, $other, $o] = [reservation($s, customer()), reservation($s, customer('01012345678')), farmOrder($s)];
    $i = app(FarmService::class)->addInstallment(actor(), $o);
    $a = pay($r->customer, $s, '900', [[$r, '300'], [$other, '600']]);
    $b = pay($other->customer, $s, '50');
    $c = payFarm($o->farm, $s, '80', [[$i, '70']]);
    $list = fn (string $page, $record) => livewire($page, ['record' => $record->id])->assertSeeLivewire(RelatedTransactions::class) && true
        ? livewire(RelatedTransactions::class, ['record' => $record]) : null;

    $list(ViewReservation::class, $r)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $c])->assertSee('300 ج.م');
    $list(ViewReservation::class, $other)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])->assertSee('600 ج.م');
    $list(ViewCustomer::class, $other->customer)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
    $list(ViewFarmOrder::class, $o)->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$a])->assertSee('70 ج.م');
    $list(ViewFarm::class, $o->farm)->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$a, $b]);
});

it('offers no money action in a closed season', function () {
    $s = season();
    [$r, $o] = [reservation($s, customer()), farmOrder($s)];
    pay($r->customer, $s, '900', [[$r, '300']]);
    payFarm($o->farm, $s, '900', [[$o, '300']]);
    $cancelled = reservation($s, customer('01012345678'));
    pay($cancelled->customer, $s, '100', [[$cancelled, '100']]);
    cancelReservation($cancelled);
    app(SeasonService::class)->close(actor(), $s, 'انتهى');

    foreach (['recordPayment', 'refund', 'moveMoney', 'setKeptAmount'] as $action) {
        viewRes($r)->assertActionHidden($action);
        viewRes($cancelled)->assertActionHidden($action);
    }
    viewOrder($o)->assertActionHidden('payFarm')->assertActionHidden('moveMoney');
    livewire(ViewCustomer::class, ['record' => $r->customer_id])->assertActionHidden('recordPayment')->assertActionHidden('refundCredit');
    livewire(ViewFarm::class, ['record' => $o->farm_id])->assertActionHidden('payFarm');
});

it('starts the heading of the list with a capital letter in English', function () {
    app()->setLocale('en');
    livewire(RelatedTransactions::class, ['record' => customer()])->assertSee('Transactions')->assertDontSee('transactions');
});
