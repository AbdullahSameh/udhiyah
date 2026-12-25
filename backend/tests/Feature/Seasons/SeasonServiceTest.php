<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Seasons\Exceptions\SeasonYearTaken;
use App\Domain\Seasons\SeasonService;
use App\Domain\Seasons\SeasonStatus;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Models\User;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->svc = app(SeasonService::class));
it('creates an open season with no selling price or slaughtering fee; the first becomes current (AC-01)', function () {
    $s = $this->svc->create(actor(), 'موسم 2027', 2027);
    expect($s)->status->toBe(SeasonStatus::Open)->is_current->toBeTrue()->selling_price_per_kg->toBeNull()->slaughter_fee_per_cow->toBeNull();
    expect($this->svc->create(actor(), 'موسم 2028', 2028)->is_current)->toBeFalse();
});
it('switches the current season explicitly', function () {
    $a = season(2027);
    $b = season(2028);
    $this->svc->setCurrent(actor(), $b);
    expect($a->fresh()->is_current)->toBeFalse()->and($this->svc->current()->id)->toBe($b->id);
});
it('rejects a second season for the same year (A-2)', function () {
    season(2027);
    expect(fn () => $this->svc->create(actor(), 'x', 2027))->toThrow(SeasonYearTaken::class);
});
it('sets, corrects and clears each customer price with history (FR-01, BD-17, A-3)', function (string $method, string $field, string $action) {
    $s = season();
    $s = $this->svc->{$method}(actor(), $s, Money::parsePositive('200'), null, $s->version);
    $s = $this->svc->{$method}(actor(), $s, Money::parsePositive('205.50'), 'تعديل', $s->version);
    $s = $this->svc->{$method}(actor(), $s, null, 'خطأ إدخال', $s->version);
    expect($s->{$field})->toBeNull()->and($s->version)->toBe(4)
        ->and(DB::table('season_price_changes')->orderBy('id')->get(['field', 'old_value', 'new_value'])->map(fn ($r) => array_values((array) $r))->all())
        ->toBe([[$field, null, 20000], [$field, 20000, 20550], [$field, 20550, null]])
        ->and(AuditLog::where('action', $action)->count())->toBe(3);
})->with([
    ['setSellingPrice', 'selling_price_per_kg', 'season.selling_price_set'],
    ['setSlaughterFee', 'slaughter_fee_per_cow', 'season.slaughter_fee_set'],
]);
it('keeps the selling price and the slaughtering fee independent (D-14)', function () {
    $s = season(feeEgp: '5000');
    expect($s->selling_price_per_kg)->toBeNull()->and($s->slaughter_fee_per_cow->piasters)->toBe(500_000);
    $s = $this->svc->setSellingPrice(actor(), $s, Money::parsePositive('200'), null, $s->version);
    expect($s->slaughter_fee_per_cow->piasters)->toBe(500_000);
});
it('requires a reason to correct an existing price or fee (D-18)', function (string $method) {
    $s = season(priceEgp: '200', feeEgp: '5000');
    expect(fn () => $this->svc->{$method}(actor(), $s, Money::parsePositive('210'), '  ', $s->version))->toThrow(ReasonRequired::class);
})->with(['setSellingPrice', 'setSlaughterFee']);
it('tells a zero fee from an unset one; leaving zero is a correction (D-25, A-13, AC-48)', function () {
    $s = season();
    expect($s->slaughter_fee_per_cow)->toBeNull();
    $s = $this->svc->setSlaughterFee(actor(), $s, Money::zero(), null, $s->version);
    expect($s->slaughter_fee_per_cow)->not->toBeNull()->and($s->slaughter_fee_per_cow->isZero())->toBeTrue()
        ->and(fn () => $this->svc->setSlaughterFee(actor(), $s, Money::parsePositive('5000'), null, $s->version))->toThrow(ReasonRequired::class);
});
it('rejects a negative fee and a zero selling price', function () {
    $s = season();
    expect(fn () => $this->svc->setSlaughterFee(actor(), $s, Money::fromPiasters(-100), null, $s->version))->toThrow(InvalidValue::class)
        ->and(fn () => $this->svc->setSellingPrice(actor(), $s, Money::zero(), null, $s->version))->toThrow(InvalidValue::class);
});
it('rejects a stale version', function () {
    $s = season();
    $stale = $s->version;
    $this->svc->setSellingPrice(actor(), $s, Money::parsePositive('200'), null, $stale);
    expect(fn () => $this->svc->setSlaughterFee(actor(), $s->fresh(), Money::parsePositive('5000'), null, $stale))->toThrow(StaleVersion::class);
});
it('never changes another season (AC-35)', function () {
    $old = season(2027, '200', '5000');
    $new = season(2028, '220', '6000');
    expect($old->fresh())->selling_price_per_kg->piasters->toBe(20000)->slaughter_fee_per_cow->piasters->toBe(500_000)
        ->and($new->fresh()->slaughter_fee_per_cow->piasters)->toBe(600_000);
});
it('locks a closed season until any active user reopens it with a reason (D-30, AC-54)', function () {
    $s = $this->svc->close(actor(), season(), 'انتهى الموسم');
    expect(fn () => $this->svc->setSellingPrice(actor(), $s, Money::parsePositive('200'), null, $s->version))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->setSlaughterFee(actor(), $s, Money::parsePositive('5000'), null, $s->version))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->reopen(actor(), $s, ' '))->toThrow(ReasonRequired::class);
    $other = user();
    expect($this->svc->reopen(actor($other), $s, 'تصحيح')->status)->toBe(SeasonStatus::Open)
        ->and(AuditLog::where('action', 'season.reopened')->sole()->actor_user_id)->toBe($other->id);
});
it('rejects inactive users', fn () => expect(fn () => $this->svc->create(actor(User::factory()->inactive()->create()), 'x', 2030))->toThrow(AuthorizationException::class));
it('changes nothing when the value is already the stored one', function () {
    $s = season(priceEgp: '200');
    expect($this->svc->setSellingPrice(actor(), $s, Money::parsePositive('200.00'), null, $s->version)->version)->toBe($s->version)
        ->and($this->svc->setSlaughterFee(actor(), $s, null, null, $s->version)->version)->toBe($s->version)
        ->and(DB::table('season_price_changes')->count())->toBe(1);
});
it('replaces a closed current season, and never makes a closed one current', function () {
    $old = season(2027);
    $new = season(2028);
    $old = $this->svc->close(actor(), $old, 'انتهى الموسم');
    expect($this->svc->setCurrent(actor(), $new)->is_current)->toBeTrue()
        ->and(fn () => $this->svc->setCurrent(actor(), $old))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->close(actor(), $old, 'مرة تانية'))->toThrow(SeasonClosed::class)
        ->and($this->svc->current()->id)->toBe($new->id);
});
it('refuses a blank name', fn () => expect(fn () => $this->svc->create(actor(), ' ', 2027))->toThrow(InvalidValue::class));
