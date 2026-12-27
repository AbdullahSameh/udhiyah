<?php

declare(strict_types=1);

use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reports\ReportService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Presentation\NoticeLevel;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo('2026-12-27 12:00:00');
    $this->s = season();
    $this->a = user();
    $this->b = user();
    $this->c = customer();
    account();
    $this->travel(1)->minutes();
    $this->start = now()->toImmutable();
});

function activity(CarbonImmutable $after, ?CarbonImmutable $until = null)
{
    return app(ReportService::class)->activity($after, $until ?? now()->toImmutable(), NoticeLevel::NEVER_TOLD);
}

it('counts what was recorded in the period, also with an earlier date (AC-67)', function () {
    $this->travel(1)->minutes();
    separately(fn () => payAs($this->a, $this->c, '1,000'));
    separately(fn () => payAs($this->b, $this->c, '500', '2026-12-20'));
    $r = separately(fn () => reservation($this->s, $this->c));
    separately(fn () => cancelReservation($r));
    $activity = activity($this->start);

    expect($activity->cashFlow->customerPayments->piasters)->toBe(150_000)->and($activity)->reservations->toBe(1)->cancelledReservations->toBe(1)->corrections->toBe(0)->backDated->toBe(1)
        ->and($activity->operationsByUser[$this->a->id])->toBe(1)->and($activity->operationsByUser[$this->b->id])->toBe(1)->and($activity->operations())->toBe(4);
});

it('takes a correction off and counts it once', function () {
    $this->travel(1)->minutes();
    $tx = separately(fn () => payAs($this->a, $this->c, '20,000', '2026-12-20'));
    separately(fn () => app(CorrectionService::class)->correct(ActorContext::panel($this->b), $tx,
        new CustomerPaymentData($this->s, $this->c, new Movement(egp('2,000'), account(), PaymentMethod::Cash, BusinessDate::today()->subDays(7)), []), 'خطأ', 'k'));

    expect(activity($this->start))->corrections->toBe(1)->backDated->toBe(1)->cashFlow->customerPayments->piasters->toBe(200_000)->operationsByUser->toBe([$this->a->id => 1, $this->b->id => 1]);
});

it('misses nothing between two periods, and has the figures of the cash flow report', function () {
    foreach (['12:02:00', '12:03:00', '12:04:00'] as $i => $time) {
        $this->travelTo("2026-12-27 {$time}");
        separately(fn () => payAs($this->a, $this->c, (string) (100 + $i)));
    }
    $border = CarbonImmutable::parse('2026-12-27 12:03:00');
    [$first, $second] = [activity($this->start, $border), activity($border)];
    expect($first->cashFlow->customerPayments->piasters)->toBe(20_100)->and($second->cashFlow->customerPayments->piasters)->toBe(10_200)
        ->and($first->operations() + $second->operations())->toBe(3)
        ->and(app(ReportService::class)->cashFlow(new CashFlowFilter)->customerPayments->piasters)->toBe(30_300);
});
