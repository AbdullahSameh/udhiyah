<?php

declare(strict_types=1);

use App\Domain\Groups\Exceptions\CowAlreadyAssigned;
use App\Domain\Groups\Exceptions\GroupCapacityExceeded;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupCowAssignment;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('serializes concurrent additions to a nearly full group', function () {
    $s = season();
    $g = group($s);
    addMembers($g, [reservation($s, customer('01112345678'), '1/2'), reservation($s, customer('01012345678'), '1/4')]);
    $r1 = reservation($s, customer('01212345678'), '1/4');
    $r2 = reservation($s, customer('01512345678'), '1/4');
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('group_members')->insert(['group_id' => $g->id, 'reservation_id' => $r2->id, 'season_id' => $s->id, 'share_units' => 105]);
    withLockTimeout();
    expect(fn () => app(GroupAllocationService::class)->addMember(actor(), $g, $r1))->toThrow(ConcurrentModification::class);
    $b->commit();
    expect(fn () => app(GroupAllocationService::class)->addMember(actor(), $g->fresh(), $r1->fresh()))->toThrow(GroupCapacityExceeded::class)
        ->and(app(GroupAllocationService::class)->state($g->fresh()))->allocatedUnits->toBe(420)->participants->toBe(3);
});
it('lets only one of two simultaneous assignments take a cow', function () {
    $s = season();
    $c = cow(farmOrder($s));
    [$g1, $g2] = [group($s), group($s)];
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('group_cow_assignments')->insert(['group_id' => $g2->id, 'cow_id' => $c->id, 'season_id' => $s->id]);
    withLockTimeout();
    expect(fn () => app(GroupAllocationService::class)->assignCow(actor(), $g1, $c))->toThrow(ConcurrentModification::class);
    $b->commit();
    expect(fn () => app(GroupAllocationService::class)->assignCow(actor(), $g1->fresh(), $c->fresh()))->toThrow(CowAlreadyAssigned::class)
        ->and(GroupCowAssignment::whereNull('ended_at')->count())->toBe(1);
});
