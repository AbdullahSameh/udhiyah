<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\Exceptions\CowHasActiveAssignment;
use App\Domain\Farms\Exceptions\CowRemoved;
use App\Domain\Farms\FarmService;
use App\Domain\Groups\Exceptions\CowAlreadyAssigned;
use App\Domain\Groups\Exceptions\GroupAlreadyHasCow;
use App\Domain\Groups\Exceptions\GroupClosed;
use App\Domain\Groups\Exceptions\GroupHasNoCow;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupCowAssignment;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\SeasonMismatch;

beforeEach(fn () => $this->svc = app(GroupAllocationService::class));
it('assigns one cow per group and one group per cow; replacement is explicit', function () {
    $s = season();
    $o = farmOrder($s);
    [$c1, $c2] = [cow($o), cow($o)];
    [$g1, $g2] = [group($s), group($s)];
    $this->svc->assignCow(actor(), $g1, $c1);
    expect(fn () => $this->svc->assignCow(actor(), $g2, $c1))->toThrow(CowAlreadyAssigned::class)
        ->and(fn () => $this->svc->assignCow(actor(), $g1, $c2))->toThrow(GroupAlreadyHasCow::class);
    $this->svc->assignCow(actor(), $g1, $c2, replace: true, reason: 'تبديل');
    expect($g1->fresh()->activeCow->id)->toBe($c2->id)->and(GroupCowAssignment::whereNotNull('ended_at')->sole()->end_reason)->toBe('replaced')
        ->and($this->svc->state($g1->fresh())->hasCow)->toBeTrue();
});
it('creates a farm order and a group in either order, then links them (AC-05)', function () {
    $s = season();
    $g = group($s);
    $o = farmOrder($s);
    $this->svc->assignCow(actor(), $g, cow($o));
    expect($g->fresh()->activeCow)->not->toBeNull();
});
it('unassigns with a reason, leaving the group without a cow', function () {
    $s = season();
    $g = group($s);
    assignCow($g, cow(farmOrder($s)));
    $this->svc->unassignCow(actor(), $g, 'البقرة اتغيرت');
    expect($g->fresh()->activeCow)->toBeNull()->and(GroupCowAssignment::sole()->end_reason)->toBe('unassigned');
});
it('never assigns a removed cow, and never removes an assigned one (D-24)', function () {
    $s = season();
    $o = farmOrder($s);
    $c = cow($o);
    $g = group($s);
    assignCow($g, $c);
    expect(fn () => app(FarmService::class)->removeCow(actor(), $c, 'x'))->toThrow(CowHasActiveAssignment::class);
    $this->svc->unassignCow(actor(), $g, 'نفقت');
    $removed = app(FarmService::class)->removeCow(actor(), $c->fresh(), 'نفقت');
    expect(fn () => $this->svc->assignCow(actor(), $g->fresh(), $removed))->toThrow(CowRemoved::class);
});
it('keeps the cow of a closed group fixed', function () {
    $s = season();
    $o = farmOrder($s);
    $g = group($s);
    assignCow($g, cow($o));
    $g = $this->svc->closeGroup(actor(), $g, 'اكتملت');
    expect(fn () => $this->svc->unassignCow(actor(), $g, 'x'))->toThrow(GroupClosed::class)
        ->and(fn () => $this->svc->assignCow(actor(), $g, cow($o), replace: true, reason: 'x'))->toThrow(GroupClosed::class);
});
it('replaces or takes away a cow only with a reason, within one season, and logs it', function () {
    $s = season();
    $o = farmOrder($s);
    $g = group($s);
    [$c1, $c2] = [cow($o), cow($o)];
    expect(fn () => $this->svc->unassignCow(actor(), $g, 'x'))->toThrow(GroupHasNoCow::class)
        ->and(fn () => $this->svc->assignCow(actor(), $g, cow(farmOrder(season(2028)))))->toThrow(SeasonMismatch::class);
    assignCow($g, $c1);
    expect(fn () => $this->svc->assignCow(actor(), $g, $c2, replace: true))->toThrow(ReasonRequired::class)
        ->and(fn () => $this->svc->unassignCow(actor(), $g, ' '))->toThrow(ReasonRequired::class);
    $this->svc->assignCow(actor(), $g, $c2, replace: true, reason: 'تبديل');
    expect($g->fresh()->activeCow->id)->toBe($c2->id)
        ->and(AuditLog::where('action', 'group.cow_assigned')->latest('id')->first())->before->toBe(['cow_id' => $c1->id])->after->toBe(['cow_id' => $c2->id])->reason->toBe('تبديل');
    app(SeasonService::class)->close(actor(), $s, 'x');
    expect(fn () => $this->svc->assignCow(actor(), $g, $c1))->toThrow(SeasonClosed::class)
        ->and(fn () => $this->svc->unassignCow(actor(), $g, 'x'))->toThrow(SeasonClosed::class);
});
