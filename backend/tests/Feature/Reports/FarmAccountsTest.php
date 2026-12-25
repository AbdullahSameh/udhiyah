<?php

declare(strict_types=1);

use App\Domain\Farms\FarmService;
use Carbon\CarbonImmutable;

it('shows paid, remaining, overpaid and unallocated money of every farm apart', function () {
    $s = season();
    $khair = farmOrder($s, 1, '197');
    cow($khair, '450');
    $second = farmOrder($s, 1);
    cow($second, '100');                                                                    // 19,700
    payFarm($khair->farm, $s, '92,000', [[$khair, '89,550'], [$second, '700']]);
    payFarm(farm('مزرعة البركة'), $s, '500');                                                // no order at all
    farm('مزرعة النور');

    $report = reports()->farmAccounts($s->fresh());

    expect(array_map(fn ($f) => $f->farm->name, $report->farms))->toBe(['مزرعة البركة', 'مزرعة الخير'])
        ->and($report->farms[1]->summary)->paid()->piasters->toBe(9_025_000)->remaining()->piasters->toBe(1_900_000)->overpaid()->piasters->toBe(90_000)->unallocated->piasters->toBe(175_000)
        ->and($report->farms[0]->summary)->orders->toBe([])->unallocated->piasters->toBe(50_000)
        ->and(array_map(fn ($m) => $m->piasters / 100, [$report->paid(), $report->remaining(), $report->overpaid(), $report->unallocated()]))->toBe([90250, 19000, 900, 2250])
        ->and(reports()->farmAccounts($s->fresh(), farm('مزرعة البركة'))->farms)->toHaveCount(1);
});

it('lists upcoming installments with what is still planned', function () {
    $s = season();
    $o = farmOrder($s);
    $svc = app(FarmService::class);
    $add = fn (?string $due, ?string $egp, $order = null) => $svc->addInstallment(actor(), $order ?? $o, $due === null ? null : CarbonImmutable::parse($due), $egp === null ? null : egp($egp));
    [$undated, $late, $paid, $soon, $open] = [$add(null, '100'), $add('2027-04-01', '1,000'), $add('2027-01-01', '50'), $add('2027-02-01', '2,000'), $add('2027-05-01', null)];
    payFarm($o->farm, $s, '550', [[$paid, '50'], [$soon, '500']]);
    $off = farmOrder($s, 1);
    $add('2027-01-15', '700', $off);
    $svc->amendCount(actor(), $off, 0, 'اتلغى');

    $upcoming = reports()->farmAccounts($s->fresh())->upcoming;

    expect(array_map(fn ($u) => [$u->installment->id, $u->paid->piasters, $u->remaining()?->piasters], $upcoming))->toBe([
        [$soon->id, 50_000, 150_000], [$late->id, 0, 100_000], [$open->id, 0, null], [$undated->id, 0, 10_000],
    ]);
});
