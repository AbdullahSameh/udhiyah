<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\Exceptions\AgreedCountReached;
use App\Domain\Farms\Exceptions\CountBelowRegistered;
use App\Domain\Farms\Exceptions\CowRemoved;
use App\Domain\Farms\Exceptions\DuplicateCowTag;
use App\Domain\Farms\FarmOrderAmendment;
use App\Domain\Farms\FarmOrderCounts;
use App\Domain\Farms\FarmService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;

beforeEach(fn () => $this->svc = app(FarmService::class));
it('records a count-based order with unknown price and no cows (AC-04, AC-05)', function () {
    $o = farmOrder(season(), count: 10);
    expect($o->agreed_count)->toBe(10)->and($o->agreedPrice())->toBeNull()
        ->and($this->svc->counts($o))->toEqual(new FarmOrderCounts(agreed: 10, registered: 0, remaining: 10));
});
it('adds planned installments with optional due date and amount', function () {
    $o = farmOrder(season());
    $this->svc->addInstallment(actor(), $o);
    $i = $this->svc->addInstallment(actor(), $o, CarbonImmutable::parse('2027-03-01'), Money::parsePositive('50,000'));
    expect($i)->seq->toBe(2)->planned_amount->piasters->toBe(5_000_000);
});
it('stops registering at the agreed count until amended (FR-04)', function () {
    $o = farmOrder(season(), count: 1);
    cow($o);
    expect(fn () => $this->svc->registerCow(actor(), $o))->toThrow(AgreedCountReached::class);
    $o = $this->svc->amendCount(actor(), $o, 2, 'المزرعة وفرت بقرة زيادة');
    expect($this->svc->registerCow(actor(), $o)->exists)->toBeTrue()->and(FarmOrderAmendment::sole())->old_count->toBe(1)->new_count->toBe(2)
        ->and(fn () => $this->svc->amendCount(actor(), $o, 1, 'x'))->toThrow(CountBelowRegistered::class);
});
it('removes a cow with a reason, freeing its place and tag (D-24, A-16, AC-52)', function () {
    $o = farmOrder(season(), count: 2);
    cow($o);
    $b = cow($o, tag: 'A-1');
    expect(fn () => $this->svc->removeCow(actor(), $b, ' '))->toThrow(ReasonRequired::class);
    $b = $this->svc->removeCow(actor(), $b, 'مريضة');
    expect($b)->removed_at->not->toBeNull()->removed_reason->toBe('مريضة')
        ->and($this->svc->counts($o->fresh()))->toEqual(new FarmOrderCounts(agreed: 2, registered: 1, remaining: 1))
        ->and($this->svc->registerCow(actor(), $o->fresh(), 'A-1')->exists)->toBeTrue()
        ->and(fn () => $this->svc->recordWeight(actor(), $b, WeightKg::parse('450'), null, $b->version))->toThrow(CowRemoved::class)
        ->and(fn () => $this->svc->removeCow(actor(), $b, 'x'))->toThrow(CowRemoved::class);
});
it('calls off an order by amending its count to zero (D-28, AC-52)', function () {
    $o = farmOrder(season(), count: 3);
    $c = cow($o);
    expect(fn () => $this->svc->amendCount(actor(), $o, 0, 'المزرعة اعتذرت'))->toThrow(CountBelowRegistered::class);
    $this->svc->removeCow(actor(), $c, 'الطلب اتلغى');
    expect($this->svc->amendCount(actor(), $o->fresh(), 0, 'المزرعة اعتذرت')->agreed_count)->toBe(0);
});
it('requires a reason to change an existing weight', function () {
    $c = cow(farmOrder(season()), '450');
    expect(fn () => $this->svc->recordWeight(actor(), $c, WeightKg::parse('460'), null, $c->version))->toThrow(ReasonRequired::class);
    expect($this->svc->recordWeight(actor(), $c, WeightKg::parse('460'), 'إعادة وزن', $c->version)->weight_kg->centiKg)->toBe(46000)
        ->and(AuditLog::where('action', 'cow.weight_recorded')->latest('id')->first()->before)->toBe(['weight_kg' => '450.00'])
        ->and($this->svc->recordWeight(actor(), $c->fresh(), null, 'اتوزنت غلط', $c->fresh()->version)->weight_kg)->toBeNull();
});
it('keeps tags unique within one farm and season only (A-6, D-23, AC-49)', function () {
    $s = season(2027);
    $o1 = farmOrder($s, farmName: 'مزرعة الخير');
    $o2 = farmOrder($s, farmName: 'مزرعة الخير');
    $a = cow($o1, tag: 'A-12');
    $b = cow(farmOrder($s, farmName: 'مزرعة البركة'), tag: 'A-12');                         // another farm, same season
    $c = cow(farmOrder(season(2028), farmName: 'مزرعة الخير'), tag: 'A-12');                // same farm, another season
    expect(array_unique([$a->reference, $b->reference, $c->reference]))->toHaveCount(3)
        ->and(fn () => $this->svc->registerCow(actor(), $o2, ' A-١٢ '))->toThrow(DuplicateCowTag::class); // same farm and season, other order
});
it('adds a tag later and corrects it only with a reason (A-15)', function () {
    $c = cow(farmOrder(season()));
    $c = $this->svc->setCowTag(actor(), $c, 'A-7', null, $c->version);
    expect(fn () => $this->svc->setCowTag(actor(), $c, 'A-8', null, $c->version))->toThrow(ReasonRequired::class)
        ->and($this->svc->setCowTag(actor(), $c, 'A-8', 'خطأ كتابة', $c->version)->tag)->toBe('A-8');
});
it('refuses changes in a closed season', function () {
    $s = season();
    $o = farmOrder($s);
    app(SeasonService::class)->close(actor(), $s, 'x');
    expect(fn () => $this->svc->registerCow(actor(), $o))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->setSeasonPurchasePrice(actor(), $s, farm(), Money::parsePositive('197'), null, 1))->toThrow(SeasonClosed::class);
});
it('refuses a stale weight or tag, a zero installment and an impossible count', function () {
    $o = farmOrder(season());
    $c = cow($o);
    $this->svc->recordWeight(actor(), $c, WeightKg::parse('450'), null, $c->version);
    expect(fn () => $this->svc->recordWeight(actor(), $c, WeightKg::parse('460'), 'x', $c->version))->toThrow(StaleVersion::class)
        ->and(fn () => $this->svc->setCowTag(actor(), $c, 'A-1', null, $c->version))->toThrow(StaleVersion::class)
        ->and(fn () => $this->svc->addInstallment(actor(), $o, null, Money::zero()))->toThrow(InvalidValue::class)
        ->and(fn () => $this->svc->createOrder(actor(), Season::sole(), farm(), -1))->toThrow(InvalidValue::class)
        ->and(fn () => $this->svc->amendCount(actor(), $o, 3_000_000_000, 'x'))->toThrow(InvalidValue::class);
});
it('refuses every farm change that belongs to a closed season (Review Focus 5)', function () {
    $s = season();
    $o = farmOrder($s);
    $c = cow($o, '450');
    app(SeasonService::class)->close(actor(), $s, 'x');
    foreach ([
        fn () => $this->svc->createOrder(actor(), $s, farm(), 1),
        fn () => $this->svc->amendCount(actor(), $o, 11, 'x'),
        fn () => $this->svc->addInstallment(actor(), $o),
        fn () => $this->svc->setCowTag(actor(), $c, 'A-1', null, $c->version),
        fn () => $this->svc->recordWeight(actor(), $c, null, 'x', $c->version),
        fn () => $this->svc->removeCow(actor(), $c, 'x'),
    ] as $change) {
        expect($change)->toThrow(SeasonClosed::class);
    }
});
