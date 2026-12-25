<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Groups\Exceptions\GroupCapacityExceeded;
use App\Domain\Groups\Exceptions\GroupClosed;
use App\Domain\Groups\Exceptions\ParticipantLimitReached;
use App\Domain\Groups\Exceptions\ReservationAlreadyGrouped;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupFill;
use App\Domain\Groups\GroupMember;
use App\Domain\Groups\MemberEndReason;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\ShareFraction;

beforeEach(fn () => $this->svc = app(GroupAllocationService::class));
function trio(): array // Group with A=1/2, B=1/4, C=1/4 (spec §4.5 example)
{
    $s = season();
    $g = group($s);
    $rs = [reservation($s, customer('01112345678', 'A'), '1/2'), reservation($s, customer('01012345678', 'B'), '1/4'), reservation($s, customer('01212345678', 'C'), '1/4')];
    addMembers($g, $rs);

    return [$s, $g, ...$rs];
}
it('creates a group in a season with no farm orders (AC-05)', fn () => expect($this->svc->state(group(season())))->fill->toBe(GroupFill::Empty)->hasCow->toBeFalse());
it('fills 1/2 + 1/4 + 1/4 and rejects more (AC-06)', function () {
    [$s, $g] = trio();
    expect($this->svc->state($g))->fill->toBe(GroupFill::Full)->allocatedUnits->toBe(420)
        ->and(fn () => $this->svc->addMember(actor(), $g, reservation($s, customer('01512345678'), '1/7')))->toThrow(GroupCapacityExceeded::class);
    expect($this->svc->state($g->fresh())->participants)->toBe(3);
});
it('limits participants to seven (AC-06, D-02)', function () {
    $s = season();
    $g = group($s);
    $c = customer();
    addMembers($g, array_map(fn ($i) => reservation($s, $c, '1/7', "مستفيد $i"), range(1, 7)));
    expect(fn () => $this->svc->addMember(actor(), $g, reservation($s, $c, '1/7')))->toThrow(ParticipantLimitReached::class);
});
it('rejects cross-season, already grouped and cancelled reservations', function () {
    [$s, $g, $a] = trio();
    $other = group($s);
    expect(fn () => $this->svc->addMember(actor(), $other, $a))->toThrow(ReservationAlreadyGrouped::class)
        ->and(fn () => $this->svc->addMember(actor(), group(season(2028)), reservation($s, customer('01512345678'))))->toThrow(SeasonMismatch::class);
    $x = app(ReservationService::class)->cancel(actor(), reservation($s, customer('01555555555')), 'x');
    expect(fn () => $this->svc->addMember(actor(), $other, $x))->toThrow(ReservationNotActive::class);
});
it('releases a place on cancellation without other side effects (D-13, AC-08)', function () {
    [$s, $g, $a, $b, $c] = trio();
    app(ReservationService::class)->cancel(actor(), $c, 'اعتذر');
    expect($this->svc->state($g->fresh())->availableUnits)->toBe(105)
        ->and(GroupMember::where('reservation_id', $c->id)->sole())->end_reason->toBe(MemberEndReason::Cancelled)->ended_at->not->toBeNull();
    $this->svc->addMember(actor(), $g->fresh(), reservation($s, customer('01512345678', 'D'), '1/4'));
    expect($this->svc->state($g->fresh())->fill)->toBe(GroupFill::Full)->and(GroupMember::where('group_id', $g->id)->count())->toBe(4);
});
it('redistributes a freed quarter by growing another share (AC-08)', function () {
    [$s, $g, $a, $b, $c] = trio();
    $this->svc->removeMember(actor(), $c->activeMembership, 'تحرير الحصة');
    app(ReservationService::class)->changeShare(actor(), $b->fresh(), ShareFraction::parse('1/2'), 'زيادة حصة');
    expect($b->fresh()->activeMembership->share_units)->toBe(210)->and($this->svc->state($g->fresh())->allocatedUnits)->toBe(420)
        ->and(GroupMember::where('reservation_id', $b->id)->whereNotNull('ended_at')->sole()->end_reason)->toBe(MemberEndReason::ShareChanged);
});
it('leaves everything untouched when a share change does not fit (Review Focus 3)', function () {
    [$s, $g, $a, $b] = trio();
    expect(fn () => app(ReservationService::class)->changeShare(actor(), $b, ShareFraction::parse('1/2'), 'x'))->toThrow(GroupCapacityExceeded::class);
    expect($b->fresh()->share_units)->toBe(105)->and(GroupMember::where('reservation_id', $b->id)->sole()->ended_at)->toBeNull();
});
it('moves a member atomically, or not at all (Review Focus 3)', function () {
    [$s, $g, $a] = trio();
    $full = group($s);
    addMembers($full, [reservation($s, customer('01512345678'), '1/1')]);
    expect(fn () => $this->svc->moveMember(actor(), $a->activeMembership, $full, 'x'))->toThrow(GroupCapacityExceeded::class)
        ->and($a->fresh()->activeMembership->group_id)->toBe($g->id);
    $empty = group($s);
    expect($this->svc->moveMember(actor(), $a->fresh()->activeMembership, $empty, 'نقل')->group_id)->toBe($empty->id)
        ->and($this->svc->state($g->fresh())->availableUnits)->toBe(210);
});
it('blocks membership changes in a closed group', function () {
    [$s, $g] = trio();
    $g = $this->svc->closeGroup(actor(), $g, 'اكتملت');
    expect(fn () => $this->svc->removeMember(actor(), GroupMember::where('group_id', $g->id)->first(), 'x'))->toThrow(GroupClosed::class);
});
it('still cancels in a closed group; the place opens only after reopening (D-26, A-14, AC-50)', function () {
    [$s, $g, $a, $b, $c] = trio();
    $g = $this->svc->closeGroup(actor(), $g, 'اكتملت');
    app(ReservationService::class)->cancel(actor(), $c, 'اعتذر');
    $d = reservation($s, customer('01512345678', 'D'), '1/4');
    expect($this->svc->state($g->fresh())->availableUnits)->toBe(105)
        ->and(fn () => $this->svc->addMember(actor(), $g->fresh(), $d))->toThrow(GroupClosed::class);
    $this->svc->addMember(actor(), $this->svc->reopenGroup(actor(), $g->fresh(), 'بديل'), $d);
    expect($this->svc->state($g->fresh())->fill)->toBe(GroupFill::Full);
});
it('refuses group changes in a closed season', function () {
    [$s, $g] = trio();
    app(SeasonService::class)->close(actor(), $s, 'x');
    expect(fn () => $this->svc->createGroup(actor(), $s->fresh()))->toThrow(SeasonClosed::class);
});
it('changes a share, moves and removes only in open groups, and always with a reason', function () {
    [$s, $g, $a, $b] = trio();
    $other = group($s);
    $member = $b->activeMembership;
    expect(fn () => $this->svc->removeMember(actor(), $member, ' '))->toThrow(ReasonRequired::class)
        ->and(fn () => $this->svc->moveMember(actor(), $member, $other, ''))->toThrow(ReasonRequired::class);
    $this->svc->closeGroup(actor(), $other, 'x');
    expect(fn () => $this->svc->moveMember(actor(), $member, $other->fresh(), 'نقل'))->toThrow(GroupClosed::class);
    $this->svc->closeGroup(actor(), $g, 'اكتملت');
    expect(fn () => app(ReservationService::class)->changeShare(actor(), $b->fresh(), ShareFraction::parse('1/7'), 'x'))->toThrow(GroupClosed::class)
        ->and($b->fresh()->share_units)->toBe(105);
});
it('refuses to act on a membership that already ended, or to move a member to its own group', function () {
    [$s, $g, $a] = trio();
    $member = $a->activeMembership;
    expect($this->svc->moveMember(actor(), $member, $g, 'نفس المجموعة')->id)->toBe($member->id);
    $this->svc->removeMember(actor(), $member, 'خرج');
    expect(fn () => $this->svc->removeMember(actor(), $member, 'x'))->toThrow(StaleVersion::class)
        ->and(fn () => $this->svc->moveMember(actor(), $member, group($s), 'x'))->toThrow(StaleVersion::class);
});
it('writes one audit entry per membership change', function () {
    [$s, $g, $a, $b, $c] = trio();
    $this->svc->moveMember(actor(), $a->activeMembership, group($s), 'نقل');
    $this->svc->removeMember(actor(), $b->activeMembership, 'خرج');
    expect(AuditLog::where('action', 'group.member_added')->count())->toBe(3)
        ->and(AuditLog::where('action', 'group.member_moved')->sole()->reason)->toBe('نقل')
        ->and(AuditLog::where('action', 'group.member_removed')->sole()->reason)->toBe('خرج');
});
it('refuses every membership change in a closed season (Review Focus 5)', function () {
    [$s, $g, $a, $b] = trio();
    $free = reservation($s, customer('01512345678'), '1/7');
    $other = group($s);
    app(SeasonService::class)->close(actor(), $s, 'x');
    foreach ([
        fn () => $this->svc->addMember(actor(), $other, $free),
        fn () => $this->svc->removeMember(actor(), $a->activeMembership, 'x'),
        fn () => $this->svc->moveMember(actor(), $a->activeMembership, $other, 'x'),
        fn () => $this->svc->closeGroup(actor(), $g, 'x'),
        fn () => $this->svc->reopenGroup(actor(), $g, 'x'),
        fn () => app(ReservationService::class)->changeShare(actor(), $b, ShareFraction::parse('1/7'), 'x'),
        fn () => app(ReservationService::class)->cancel(actor(), $b, 'x'),
    ] as $change) {
        expect($change)->toThrow(SeasonClosed::class);
    }
});
