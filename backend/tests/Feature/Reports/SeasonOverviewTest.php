<?php

declare(strict_types=1);

use App\Domain\Farms\FarmService;

it('counts groups, shares and cows', function () {
    $s = season();
    $c = customer();
    $r = fn (string $share) => reservation($s, $c, $share);
    $khair = farmOrder($s, 3);
    seat($s, [$r('1/2'), $r('1/2')], cow($khair));                                          // full
    seat($s, [$r('1/4')], cow($khair));                                                     // room
    addMembers(group($s), [$r('1/1')]);                                                     // full, waits for a cow
    group($s);                                                                              // empty: nobody waits
    app(FarmService::class)->removeCow(actor(), cow($khair), 'مريضة');
    $baraka = farmOrder($s, 4, null, 'مزرعة البركة');
    farmOrder($s, 1, null, 'مزرعة البركة');
    cow($baraka);
    cancelReservation($r('1/7'));
    $r('1/7');                                                                              // in no group
    reservation(season(2028), $c);

    $overview = reports()->overview($s->fresh());

    expect($overview)
        ->activeReservations->toBe(5)->cancelledReservations->toBe(1)->withoutGroup->toBe(1)
        ->bookedUnits->toBe(420 + 105 + 420 + 60)
        ->fullGroups->toBe(2)->groupsWithRoom->toBe(2)->groupsWaitingForCow->toBe(1)
        ->and(array_map(fn ($f) => [$f->farm->name, $f->counts->agreed, $f->counts->registered, $f->counts->remaining], $overview->farms))
        ->toBe([['مزرعة البركة', 5, 1, 4], ['مزرعة الخير', 3, 2, 1]]);
});
