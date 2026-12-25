<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\AllocationStatus;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\Exceptions\AllocationsFixed;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\MoneyAlreadyUsed;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Exceptions\InvalidValue;

it('allocates a deposit later', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '10,000');
    app(AllocationService::class)->allocate(actor(), $tx, new AllocationLine($r, egp('4000')));

    expect(balances()->reservationNetPaid($r)->piasters)->toBe(400_000)
        ->and(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(600_000)
        ->and(AuditLog::where('action', 'allocation.created')->sole()->after)->toBe(['amount' => 400_000, 'reservation_id' => $r->id]);
});

it('refuses to allocate more than is left, an expense, or in a closed season', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '1000', [[$r, '600']]);
    $expense = spend($s, OutflowCategory::Other, '100');
    $allocate = fn (FinancialTransaction $tx, string $egp) => fn () => app(AllocationService::class)->allocate(actor(), $tx, new AllocationLine($r, egp($egp)));

    expect($allocate($tx, '401'))->toThrow(AllocationExceedsPayment::class)
        ->and($allocate($expense, '100'))->toThrow(AllocationsFixed::class);

    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    expect($allocate($tx, '1'))->toThrow(SeasonClosed::class);
});

it('moves 900 from an overpaid order to another order of the farm (AC-53)', function () {
    $s = season();
    [$a, $b] = [farmOrder($s, 1, '195'), farmOrder($s, 1)];
    cow($a, '450');
    cow($b, '450');
    payFarm($a->farm, $s, '88,650', [[$a, '88,650']]);
    payFarm($a->farm, $s, '85,750', [[$b, '85,750']]);

    app(AllocationService::class)->moveMoney(actor(), $a, $b, egp('900'), 'تسوية');

    expect(balances()->farmOrder($a->fresh())->overpaid()->piasters)->toBe(0)
        ->and(balances()->farmOrder($b->fresh())->remaining()->piasters)->toBe(110_000)   // 87,750 − 86,650
        ->and(FinancialTransaction::count())->toBe(2)
        ->and(AuditLog::where('action', 'allocation.moved')->count())->toBe(1);
});

it('takes the newest money first and puts the leftover back on its installment', function () {
    $s = season();
    [$a, $b] = [farmOrder($s), farmOrder($s)];
    $installment = app(FarmService::class)->addInstallment(actor(), $a);
    payFarm($a->farm, $s, '3000', [[$a, '3000']]);
    payFarm($a->farm, $s, '5000', [[$installment, '5000']]);

    app(AllocationService::class)->moveMoney(actor(), $a, $b, egp('2000'), 'تسوية');

    expect(balances()->installmentPaid($installment)->piasters)->toBe(300_000)
        ->and(balances()->farmOrderPaid($a)->piasters)->toBe(600_000)
        ->and(balances()->farmOrderPaid($b)->piasters)->toBe(200_000);
});

it('moves a cancelled reservation\'s money to another reservation (AC-08)', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $first = pay($a->customer, $s, '6000', [[$a, '6000']]);
    $second = pay($a->customer, $s, '4000', [[$a, '4000']]);
    app(ReservationService::class)->cancel(actor(), $a, 'اعتذر');

    $moved = app(AllocationService::class)->moveMoney(actor(), $a, $b, egp('7000'), 'نقل');

    expect(balances()->reservationNetPaid($a)->piasters)->toBe(300_000)
        ->and(balances()->reservationNetPaid($b)->piasters)->toBe(700_000)
        ->and(array_map(fn ($x) => [$x->transaction_id, $x->amount->piasters], $moved))->toBe([[$second->id, 400_000], [$first->id, 300_000]])
        ->and(balances()->customerCredit($a->customer_id, $s->id)->piasters)->toBe(0);
});

it('shows voided farm money as unallocated', function () {
    $s = season();
    $o = farmOrder($s);
    $a = payFarm($o->farm, $s, '88,650', [[$o, '88,650']])->activeAllocations->sole();
    app(AllocationService::class)->void(actor(), $a, 'طلب آخر');

    expect(balances()->farmUnallocated($o->farm_id, $s->id)->piasters)->toBe(8_865_000)->and(balances()->farmOrderPaid($o)->piasters)->toBe(0);
});

it('keeps the history of a voided allocation', function () {
    $s = season();
    $r = reservation($s, customer());
    $a = pay($r->customer, $s, '500', [[$r, '500']])->activeAllocations->sole();
    $svc = app(AllocationService::class);

    expect(fn () => $svc->void(actor(), $a, ' '))->toThrow(ReasonRequired::class);
    $actor = actor();
    $voided = $svc->void($actor, $a, 'خطأ في الحجز');

    expect($voided)->status->toBe(AllocationStatus::Voided)->void_reason->toBe('خطأ في الحجز')->voided_by_user_id->toBe($actor->user->id)->voided_at->not->toBeNull()
        ->and(AuditLog::where('action', 'allocation.voided')->sole()->reason)->toBe('خطأ في الحجز')
        ->and(fn () => $svc->void(actor(), $a, 'مرة أخرى'))->toThrow(StaleVersion::class)
        ->and(PaymentAllocation::count())->toBe(1);
});

it('refuses to move to another farm, another season, a cancelled reservation, itself, or from a reservation to an order', function () {
    [$s, $next] = [season(2027), season(2028)];
    $c = customer();
    [$r, $cancelled, $later] = [reservation($s, $c), reservation($s, $c), reservation($next, $c)];
    app(ReservationService::class)->cancel(actor(), $cancelled, 'اعتذر');
    [$o, $otherFarm] = [farmOrder($s), farmOrder($s, farmName: 'مزرعة البركة')];
    pay($c, $s, '1000', [[$r, '1000']]);
    payFarm($o->farm, $s, '1000', [[$o, '1000']]);
    $move = fn ($from, $to) => fn () => app(AllocationService::class)->moveMoney(actor(), $from, $to, egp('100'), 'نقل');

    expect($move($o, $otherFarm))->toThrow(InvalidAllocationTarget::class)
        ->and($move($r, $later))->toThrow(SeasonMismatch::class)
        ->and($move($r, $cancelled))->toThrow(ReservationNotActive::class)
        ->and($move($r, $r))->toThrow(InvalidAllocationTarget::class)
        ->and($move($r, $o))->toThrow(InvalidAllocationTarget::class)
        ->and(PaymentAllocation::where('status', 'voided')->count())->toBe(0);
});

it('refuses more than the reservation or order still has', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    [$x, $y] = [farmOrder($s), farmOrder($s)];
    pay($a->customer, $s, '1000', [[$a, '1000']]);
    payFarm($x->farm, $s, '1000', [[$x, '1000']]);
    $svc = app(AllocationService::class);

    expect(fn () => $svc->moveMoney(actor(), $a, $b, egp('1000.01'), 'نقل'))->toThrow(MoneyAlreadyUsed::class)
        ->and(fn () => $svc->moveMoney(actor(), $x, $y, egp('1000.01'), 'نقل'))->toThrow(AllocationExceedsPayment::class)
        ->and(fn () => $svc->moveMoney(actor(), $a, $b, egp('0'), 'نقل'))->toThrow(InvalidValue::class)
        ->and(balances()->reservationNetPaid($a)->piasters)->toBe(100_000)->and(PaymentAllocation::count())->toBe(2);
});
