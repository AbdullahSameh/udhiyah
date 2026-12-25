<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\CustomerService;
use App\Domain\Farms\Exceptions\InstallmentHasPayments;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AllocationService;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Exceptions\InvalidValue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/*
 * Every method that edits plain details: how to make the record, how to call the method with new values, what the audit log
 * says before and after. $version is only used by the methods that check it.
 */
$details = [
    'season' => [
        fn ($s) => $s,
        fn ($r, $version) => app(SeasonService::class)->updateDetails(actor(), $r, 'موسم الأضحى', CarbonImmutable::parse('2027-05-01'), CarbonImmutable::parse('2027-05-20'), $version),
        'season', ['name' => 'موسم 2027', 'starts_on' => null, 'ends_on' => null], ['name' => 'موسم الأضحى', 'starts_on' => '2027-05-01', 'ends_on' => '2027-05-20'],
    ],
    'customer' => [
        fn ($s) => customer(),
        fn ($r) => app(CustomerService::class)->updateNotes(actor(), $r, 'يفضل الاتصال مساء'),
        'customer', ['notes' => null], ['notes' => 'يفضل الاتصال مساء'],
    ],
    'reservation' => [
        fn ($s) => reservation($s, customer(), beneficiary: 'والده'),
        fn ($r, $version) => app(ReservationService::class)->updateDetails(actor(), $r, 'والدته', 'يستلم بنفسه', $version),
        'reservation', ['beneficiary_name' => 'والده', 'notes' => null], ['beneficiary_name' => 'والدته', 'notes' => 'يستلم بنفسه'],
    ],
    'farm owner' => [
        fn ($s) => farm()->owner,
        fn ($r) => app(FarmService::class)->updateOwner(actor(), $r, 'الحاج سيد', '01000000000', 'ملاحظة'),
        'farm_owner', ['name' => 'صاحب مزرعة الخير', 'phone' => null, 'notes' => null], ['name' => 'الحاج سيد', 'phone' => '01000000000', 'notes' => 'ملاحظة'],
    ],
    'farm' => [
        fn ($s) => farm(),
        fn ($r) => app(FarmService::class)->updateFarm(actor(), $r, 'مزرعة النور', 'الفيوم', 'ملاحظة'),
        'farm', ['name' => 'مزرعة الخير', 'location' => null, 'notes' => null], ['name' => 'مزرعة النور', 'location' => 'الفيوم', 'notes' => 'ملاحظة'],
    ],
    'farm order' => [
        fn ($s) => farmOrder($s),
        fn ($r, $version) => app(FarmService::class)->updateOrderNotes(actor(), $r, 'التسليم صباحا', $version),
        'farm_order', ['notes' => null], ['notes' => 'التسليم صباحا'],
    ],
    'installment' => [
        fn ($s) => app(FarmService::class)->addInstallment(actor(), farmOrder($s), CarbonImmutable::parse('2027-03-01'), egp('500')),
        fn ($r) => app(FarmService::class)->updateInstallment(actor(), $r, null, egp('700'), 'بعد العيد'),
        'farm_installment', ['due_on' => '2027-03-01', 'planned_amount' => 50_000, 'notes' => null], ['due_on' => null, 'planned_amount' => 70_000, 'notes' => 'بعد العيد'],
    ],
    'group' => [
        fn ($s) => group($s),
        fn ($r, $version) => app(GroupAllocationService::class)->updateNotes(actor(), $r, 'الذبح أول يوم', $version),
        'group', ['notes' => null], ['notes' => 'الذبح أول يوم'],
    ],
];

it('changes details and keeps what they were', function (Closure $make, Closure $edit, string $entity, array $before, array $after) {
    $record = $make(season());
    $saved = $edit($record, $record->version);

    $log = AuditLog::where('action', "{$entity}.details_changed")->sole();
    expect($saved)->toBeInstanceOf(Model::class)->id->toBe($record->id)->and($log->entity_id)->toBe($record->id)
        ->and($log->before)->toEqual($before)->and($log->after)->toEqual($after)
        ->and($saved->version)->toBe($record->version === null ? null : $record->version + 1);

    $again = $edit($saved, $saved->version); // the same values again
    expect(AuditLog::where('action', "{$entity}.details_changed")->count())->toBe(1)->and($again->version)->toBe($saved->version);
})->with($details);

it('refuses an old version', function (Closure $make, Closure $edit) {
    $record = $make(season());

    expect(fn () => $edit($record, $record->version - 1))->toThrow(StaleVersion::class)
        ->and(AuditLog::where('action', 'like', '%.details_changed')->count())->toBe(0);
})->with(array_intersect_key($details, array_flip(['season', 'reservation', 'farm order', 'group'])));

it('edits nothing of a closed season, but still customers, farms and owners', function (Closure $make, Closure $edit, string $entity) {
    $record = $make($s = season());
    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    $record->refresh();

    in_array($entity, ['customer', 'farm', 'farm_owner'], true)
        ? expect($edit($record, null)->id)->toBe($record->id)
        : expect(fn () => $edit($record, $record->version))->toThrow(SeasonClosed::class);
})->with($details);

it('records only the fields that changed', function () {
    app(FarmService::class)->updateFarm(actor(), farm(), 'مزرعة الخير', 'الفيوم', null);

    expect(AuditLog::where('action', 'farm.details_changed')->sole())->before->toEqual(['location' => null])->after->toEqual(['location' => 'الفيوم']);
});

it('edits the notes of a closed group and of a cancelled reservation', function () {
    $s = season();
    $g = app(GroupAllocationService::class)->closeGroup(actor(), group($s), 'اكتملت');
    $r = cancelReservation(reservation($s, customer()));

    expect(app(GroupAllocationService::class)->updateNotes(actor(), $g, 'ن', $g->version)->notes)->toBe('ن')
        ->and(app(ReservationService::class)->updateDetails(actor(), $r, null, 'ن', $r->version)->notes)->toBe('ن');
});

it('refuses an empty name and a planned amount of 0', function () {
    $s = season();
    $svc = app(FarmService::class);
    $i = $svc->addInstallment(actor(), farmOrder($s));

    expect(fn () => $svc->updateFarm(actor(), farm(), ' ', null, null))->toThrow(InvalidValue::class)
        ->and(fn () => app(SeasonService::class)->updateDetails(actor(), $s, '', null, null, $s->version))->toThrow(InvalidValue::class)
        ->and(fn () => $svc->updateInstallment(actor(), $i, null, egp('0'), null))->toThrow(InvalidValue::class);
});

it('removes a planned installment and keeps its values in the audit log', function () {
    $svc = app(FarmService::class);
    $o = farmOrder(season());
    [$a, $b, $c] = [$svc->addInstallment(actor(), $o), $svc->addInstallment(actor(), $o, CarbonImmutable::parse('2027-03-01'), egp('500'), 'ن'), $svc->addInstallment(actor(), $o)];
    $svc->removeInstallment(actor(), $b);

    expect($o->installments()->orderBy('seq')->pluck('seq')->all())->toBe([1, 3])
        ->and(AuditLog::where('action', 'farm_installment.removed')->sole()->before)->toEqual(['farm_order_id' => $o->id, 'seq' => 2, 'due_on' => '2027-03-01', 'planned_amount' => 50_000, 'notes' => 'ن']);
});

it('never removes an installment that had money on it', function () {
    $s = season();
    $o = farmOrder($s);
    $svc = app(FarmService::class);
    $i = $svc->addInstallment(actor(), $o);
    $tx = payFarm($o->farm, $s, '100', [[$i, '100']]);
    expect(fn () => $svc->removeInstallment(actor(), $i))->toThrow(InstallmentHasPayments::class);

    app(AllocationService::class)->void(actor(), $tx->allocations()->sole(), 'غلط');
    expect(fn () => $svc->removeInstallment(actor(), $i))->toThrow(InstallmentHasPayments::class);
});
