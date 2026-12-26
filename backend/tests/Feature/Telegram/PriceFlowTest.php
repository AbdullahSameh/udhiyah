<?php

declare(strict_types=1);

use App\Domain\Finance\PaymentAllocation;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Support\Money;

beforeEach(fn () => fakeTelegram());

function opensPrices(User $u): void
{
    says($u, '/menu');
    taps($u, 'أسعار الموسم');
}

it('corrects the fee with preview, reason and confirmation (AC-44)', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    $r = finalReservation($s);
    pay($r->customer, $s, '23,750', [[$r, '23,750']]);
    $before = PaymentAllocation::query()->get()->toArray();
    opensPrices($u);
    expect(lastMessage($u))->toContain('200', '5,000');
    taps($u, 'رسوم الذبح للبقرة');
    says($u, '6,000');
    expect(lastMessage($u))->toContain('السبب');
    says($u, 'الجزار رفع السعر');
    expect(lastMessage($u))->toContain($r->reference, '23,750', '24,000', 'من 5,000 ج.م إلى 6,000 ج.م')->and($s->fresh()->slaughter_fee_per_cow->piasters)->toBe(500_000);
    taps($u, 'تأكيد');
    expect($s->fresh()->slaughter_fee_per_cow->piasters)->toBe(600_000)->and(PaymentAllocation::query()->get()->toArray())->toBe($before);
});

it('sets a free fee only when 0 is chosen or typed (D-25)', function () {
    $u = linkedUser();
    $s = currentSeason();
    opensPrices($u);
    expect(lastMessage($u))->toContain('لم تُحدد بعد');
    taps($u, 'رسوم الذبح للبقرة');
    says($u, '-');
    expect($s->fresh()->slaughter_fee_per_cow)->toBeNull();
    taps($u, '0 (مجانًا)');
    expect(lastMessage($u))->toContain('0 (مجانًا)');
    taps($u, 'تأكيد');
    expect($s->fresh()->slaughter_fee_per_cow->piasters)->toBe(0)->and(lastMessage($u))->toContain('0 (مجانًا)');
});

it('clears a price with a reason', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200');
    opensPrices($u);
    taps($u, 'سعر البيع للكيلو');
    taps($u, 'مسح القيمة');
    says($u, 'لم يتحدد');
    taps($u, 'تأكيد');
    expect($s->fresh()->selling_price_per_kg)->toBeNull();
});

it('sees a price that the panel changed meanwhile and shows the card again (Review Focus 4)', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    finalReservation($s);
    opensPrices($u);
    taps($u, 'سعر البيع للكيلو');
    says($u, '210');
    says($u, 'اتفاق');
    app(SeasonService::class)->setSellingPrice(actor(), $s->fresh(), Money::fromPiasters(20_500), 'من اللوحة', $s->fresh()->version);
    taps($u, 'تأكيد');
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(20_500)->and(lastMessage($u))->toContain('من 205 ج.م إلى 210 ج.م');
    taps($u, 'تأكيد');
    expect($s->fresh()->selling_price_per_kg->piasters)->toBe(21_000);
});
