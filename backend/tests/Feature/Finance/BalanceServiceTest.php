<?php

declare(strict_types=1);

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\TransferData;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use Illuminate\Support\Facades\DB;

it('leaves 13,750 of a 23,750 share after a 10,000 deposit (AC-03)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    seat($s, [$r]);
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    expect(balances()->reservation($r->fresh()))->remaining()->piasters->toBe(1_375_000)->overpaid()->piasters->toBe(0);
});

it('shows a customer who paid too much as overpaid, not as owing less than zero', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    seat($s, [$r]);
    pay($r->customer, $s, '24,000', [[$r, '24,000']]);

    expect(balances()->reservation($r->fresh()))->balance()->piasters->toBe(-25_000)->remaining()->piasters->toBe(0)->overpaid()->piasters->toBe(25_000);
});

it('shows what was paid but no remaining amount while the fee is missing (AC-40)', function () {
    $s = season(priceEgp: '200');
    $r = reservation($s, customer());
    seat($s, [$r]);
    pay($r->customer, $s, '5000', [[$r, '5000']]);

    expect(balances()->reservation($r->fresh()))->netPaid->piasters->toBe(500_000)->remaining()->toBeNull()->overpaid()->toBeNull();
});

it('counts a payment for others once, on their reservations (AC-18)', function () {
    $s = season();
    $rs = [reservation($s, customer()), reservation($s, customer('01012345678')), reservation($s, customer('01212345678'))];
    pay($rs[0]->customer, $s, '30,000', array_map(fn ($r) => [$r, '10,000'], $rs));

    expect(array_map(fn ($r) => balances()->reservationNetPaid($r)->piasters, $rs))->toBe([1_000_000, 1_000_000, 1_000_000])
        ->and(balances()->customerCredit($rs[0]->customer_id, $s->id)->piasters)->toBe(0)
        ->and(balances()->account(account())->piasters)->toBe(3_000_000);
});

it('keeps unallocated money as the payer\'s credit in that season only (A-20)', function () {
    [$s, $next] = [season(2027), season(2028)];
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '4000']]);

    expect(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(600_000)
        ->and(balances()->customerCredit($r->customer_id, $next->id)->piasters)->toBe(0);
});

it('sums up a customer across their reservations', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $c = customer();
    [$owing, $over, $cancelled, $open] = [reservation($s, $c), reservation($s, $c), reservation($s, $c), reservation($s, $c)];
    seat($s, [$owing, $over]);
    pay($c, $s, '42,000', [[$owing, '10,000'], [$over, '24,000'], [$cancelled, '3000'], [$open, '2000']]);
    app(ReservationService::class)->cancel(actor(), $cancelled, 'اعتذر');

    expect(balances()->customer($c, $s))
        ->remaining()->piasters->toBe(1_375_000)
        ->overpaid()->piasters->toBe(25_000)
        ->creditOnCancelled()->piasters->toBe(300_000)
        ->unallocatedCredit->piasters->toBe(300_000)
        ->notFinalCount()->toBe(1)
        ->reservations->toHaveCount(4);
});

it('shows a farm order as overpaid by 900 and changes nothing (AC-53)', function () {
    $s = season();
    $o = farmOrder($s, count: 1, priceEgp: '197');
    cow($o, '450');
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);
    $rows = fn () => [FinancialTransaction::count(), PaymentAllocation::count(), FarmInstallment::count()];
    $before = $rows();
    farmPrice($s, $o->farm, '195', 'اتفاق جديد');

    expect(balances()->farmOrder($o->fresh()))->payable->amount->piasters->toBe(8_775_000)->paid->piasters->toBe(8_865_000)
        ->remaining()->piasters->toBe(0)->overpaid()->piasters->toBe(90_000)->and($rows())->toBe($before);
});

it('never nets one order\'s overpayment against another', function () {
    $s = season();
    [$over, $under, $open] = [farmOrder($s, 1, '195'), farmOrder($s, 1), farmOrder($s, 2)];
    cow($over, '450');
    cow($under, '450');
    payFarm($over->farm, $s, '180,000', [[$over, '88,650'], [$under, '85,750'], [$open, '5000']]);

    expect(balances()->farm($over->farm, $s))->overpaid()->piasters->toBe(90_000)->remaining()->piasters->toBe(200_000)
        ->paid()->piasters->toBe(17_940_000)->unallocated->piasters->toBe(60_000)->notFinalCount()->toBe(1);
});

it('counts money on an installment as paid on its order, not twice', function () {
    $s = season();
    $o = farmOrder($s);
    $installment = app(FarmService::class)->addInstallment(actor(), $o, plannedAmount: egp('50,000'));
    payFarm($o->farm, $s, '60,000', [[$o, '10,000'], [$installment, '50,000']]);

    expect(balances()->farmOrderPaid($o)->piasters)->toBe(6_000_000)
        ->and(balances()->installmentPaid($installment)->piasters)->toBe(5_000_000)
        ->and(balances()->farmUnallocated($o->farm_id, $s->id)->piasters)->toBe(0);
});

it('shows an order called off after a payment as overpaid (AC-52)', function () {
    $s = season();
    $o = farmOrder($s, 1);
    payFarm($o->farm, $s, '20,000', [[$o, '20,000']]);
    app(FarmService::class)->amendCount(actor(), $o, 0, 'أُلغي');

    expect(balances()->farmOrder($o->fresh()))->payable->amount->piasters->toBe(0)->overpaid()->piasters->toBe(2_000_000);
});

it('moves money between accounts without changing the total', function () {
    $s = season();
    [$box, $bank] = [account(openingEgp: '1000'), account('بنك')];
    pay(customer(), $s, '5000', account: $box);
    app(PaymentService::class)->postTransfer(actor(), new TransferData($s, move('2000', $box), $bank), 'k');

    expect([balances()->account($box)->piasters, balances()->account($bank)->piasters])->toBe([400_000, 200_000]);
});

it('lets an account go below zero (A-19)', function () {
    $s = season();
    payFarm(farm(), $s, '1000');

    expect(balances()->account(account())->piasters)->toBe(-100_000);
});

it('reads the paid amount of many reservations with one query', function () {
    $s = season();
    $c = customer();
    [$a, $b] = [reservation($s, $c), reservation($s, $c)];
    pay($c, $s, '1500', [[$a, '700'], [$a, '300'], [$b, '500']]);
    DB::enableQueryLog();

    expect(array_map(fn ($m) => $m->piasters, balances()->netPaidByReservation([$a->id, $b->id])))->toBe([$a->id => 100_000, $b->id => 50_000])
        ->and(DB::getQueryLog())->toHaveCount(1)
        ->and(balances()->selectNetPaid(Reservation::query()->orderBy('id'))->get()->pluck('net_paid')->all())->toBe([100_000, 50_000]);
});
