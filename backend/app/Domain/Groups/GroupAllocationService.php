<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Domain\Audit\AuditService;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Exceptions\CowRemoved;
use App\Domain\Groups\Exceptions\CowAlreadyAssigned;
use App\Domain\Groups\Exceptions\GroupAlreadyHasCow;
use App\Domain\Groups\Exceptions\GroupCapacityExceeded;
use App\Domain\Groups\Exceptions\GroupClosed;
use App\Domain\Groups\Exceptions\GroupHasNoCow;
use App\Domain\Groups\Exceptions\ParticipantLimitReached;
use App\Domain\Groups\Exceptions\ReservationAlreadyGrouped;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonGuard;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\DetailsEditor;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\ShareFraction;
use App\Support\Text;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who shares which cow. Every change locks the season, then the reservation, then the
 * groups by ascending id, then the cow, so two people working at once wait for each other instead of deadlocking.
 */
final readonly class GroupAllocationService
{
    public const int MAX_PARTICIPANTS = 7;

    public function __construct(private AuditService $audit, private DetailsEditor $details) {}

    public function createGroup(ActorContext $actor, Season $season, ?string $notes = null): CowGroup
    {
        $actor->assertActive();
        $notes = Text::optional($notes, 'notes', Text::MAX_NOTES);

        return Transactions::run(function () use ($actor, $season, $notes): CowGroup {
            SeasonGuard::lockOpen($season->id);
            $group = CowGroup::create(['season_id' => $season->id, 'notes' => $notes]);
            $this->audit->record($actor, 'group.created', 'group', $group->id, after: ['season_id' => $season->id]);

            return $group->refresh();
        });
    }

    public function addMember(ActorContext $actor, CowGroup $group, Reservation $reservation): GroupMember
    {
        $actor->assertActive();

        return Transactions::run(function () use ($actor, $group, $reservation): GroupMember {
            SeasonGuard::lockOpen($group->season_id);

            if ($reservation->season_id !== $group->season_id) {
                throw new SeasonMismatch;
            }

            $reservation = $this->lockReservation($reservation->id);
            $group = $this->lockOpenGroup($group->id);

            if (! $reservation->isActive()) {
                throw new ReservationNotActive;
            }

            if ($reservation->activeMembership()->exists()) {
                throw new ReservationAlreadyGrouped;
            }

            $member = $this->start($actor, $group, $reservation, $reservation->share_units);
            $this->audit->record($actor, 'group.member_added', 'group', $group->id, after: [
                'reservation_id' => $reservation->id, 'share' => (string) $reservation->share(),
            ]);

            return $member;
        });
    }

    public function removeMember(ActorContext $actor, GroupMember $member, string $reason): void
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        Transactions::run(function () use ($actor, $member, $reason): void {
            $member = $this->lockActiveMember($member);
            $group = $this->lockOpenGroup($member->group_id);
            $this->end($actor, $member, MemberEndReason::Released);
            $this->audit->record($actor, 'group.member_removed', 'group', $group->id, ['reservation_id' => $member->reservation_id], reason: $reason);
        });
    }

    public function moveMember(ActorContext $actor, GroupMember $member, CowGroup $target, string $reason): GroupMember
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $member, $target, $reason): GroupMember {
            $member = $this->lockActiveMember($member);

            if ($target->season_id !== $member->season_id) {
                throw new SeasonMismatch;
            }

            $groups = $this->lockGroups($member->group_id, $target->id);

            if ($groups->contains(fn (CowGroup $g) => ! $g->isOpen())) {
                throw new GroupClosed;
            }

            if ($member->group_id === $target->id) {
                return $member;
            }

            $this->end($actor, $member, MemberEndReason::Moved);
            $moved = $this->start($actor, $target, $member->reservation, $member->share_units);
            $this->audit->record($actor, 'group.member_moved', 'reservation', $member->reservation_id,
                ['group_id' => $member->group_id], ['group_id' => $target->id], $reason);

            return $moved;
        });
    }

    /** Taking the place of another cow must be asked for with $replace and a reason. */
    public function assignCow(ActorContext $actor, CowGroup $group, Cow $cow, bool $replace = false, ?string $reason = null): GroupCowAssignment
    {
        $actor->assertActive();
        $reason = Reason::optional($reason);

        return Transactions::run(function () use ($actor, $group, $cow, $replace, $reason): GroupCowAssignment {
            SeasonGuard::lockOpen($group->season_id);

            if ($cow->season_id !== $group->season_id) {
                throw new SeasonMismatch;
            }

            $group = $this->lockOpenGroup($group->id);
            $cow = Cow::query()->lockForUpdate()->findOrFail($cow->id);

            if ($cow->isRemoved()) {
                throw new CowRemoved;
            }

            if ($cow->activeAssignment()->exists()) {
                throw new CowAlreadyAssigned;
            }

            $current = $this->activeAssignment($group);

            if ($current !== null) {
                if (! $replace) {
                    throw new GroupAlreadyHasCow;
                }

                $reason = Reason::required($reason);
                $this->endAssignment($actor, $current, 'replaced');
            }

            $assignment = $group->assignments()->create([
                'cow_id' => $cow->id,
                'season_id' => $group->season_id,
                'started_at' => now(),
                'started_by_user_id' => $actor->user->id,
            ]);
            $this->audit->record($actor, 'group.cow_assigned', 'group', $group->id,
                ['cow_id' => $current?->cow_id], ['cow_id' => $cow->id], $reason);

            return $assignment->refresh();
        });
    }

    public function unassignCow(ActorContext $actor, CowGroup $group, string $reason): void
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        Transactions::run(function () use ($actor, $group, $reason): void {
            SeasonGuard::lockOpen($group->season_id);
            $group = $this->lockOpenGroup($group->id);
            $current = $this->activeAssignment($group) ?? throw new GroupHasNoCow;
            $this->endAssignment($actor, $current, 'unassigned');
            $this->audit->record($actor, 'group.cow_unassigned', 'group', $group->id, ['cow_id' => $current->cow_id], reason: $reason);
        });
    }

    /** Also of a closed group. */
    public function updateNotes(ActorContext $actor, CowGroup $group, ?string $notes, int $expectedVersion): CowGroup
    {
        $actor->assertActive();
        $values = ['notes' => Text::optional($notes, 'notes', Text::MAX_NOTES)];

        return Transactions::run(function () use ($actor, $group, $values, $expectedVersion): CowGroup {
            SeasonGuard::lockOpen($group->season_id);

            return $this->details->save($actor, 'group', $this->lockGroups($group->id)->sole(), $values, $expectedVersion);
        });
    }

    public function closeGroup(ActorContext $actor, CowGroup $group, string $reason): CowGroup
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $group, $reason): CowGroup {
            SeasonGuard::lockOpen($group->season_id);
            $group = $this->lockOpenGroup($group->id);
            $group->update(['status' => GroupStatus::Closed, 'version' => $group->version + 1]);
            $this->audit->record($actor, 'group.closed', 'group', $group->id, reason: $reason);

            return $group->refresh();
        });
    }

    public function reopenGroup(ActorContext $actor, CowGroup $group, string $reason): CowGroup
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $group, $reason): CowGroup {
            SeasonGuard::lockOpen($group->season_id);
            $group = $this->lockGroups($group->id)->sole();

            if ($group->isOpen()) {
                return $group;
            }

            $group->update(['status' => GroupStatus::Open, 'version' => $group->version + 1]);
            $this->audit->record($actor, 'group.reopened', 'group', $group->id, reason: $reason);

            return $group->refresh();
        });
    }

    public function state(CowGroup $group): GroupState
    {
        $participants = $group->activeMembers()->count();
        $units = (int) $group->activeMembers()->sum('share_units');

        return new GroupState(
            participants: $participants,
            allocatedUnits: $units,
            availableUnits: ShareFraction::TOTAL_UNITS - $units,
            fill: GroupFill::of($participants, $units),
            hasCow: $group->activeCow()->exists(),
            status: $group->status,
        );
    }

    /** @internal Only for ReservationService, which already holds the season and reservation locks. */
    public function resizeMembership(ActorContext $actor, Reservation $reservation, ShareFraction $share): void
    {
        $member = $reservation->activeMembership()->first();

        if ($member === null) {
            return;
        }

        $group = $this->lockOpenGroup($member->group_id);
        $this->end($actor, $member, MemberEndReason::ShareChanged);
        $this->start($actor, $group, $reservation, $share->units());
    }

    /** @internal Only for ReservationService. The one membership change a closed group allows (D-26). */
    public function endForCancellation(ActorContext $actor, Reservation $reservation): void
    {
        $member = $reservation->activeMembership()->first();

        if ($member === null) {
            return;
        }

        $this->lockGroups($member->group_id);
        $this->end($actor, $member, MemberEndReason::Cancelled);
    }

    /** Call it under the group's lock. The database checks the same limits again. */
    private function start(ActorContext $actor, CowGroup $group, Reservation $reservation, int $units): GroupMember
    {
        if ($group->activeMembers()->count() >= self::MAX_PARTICIPANTS) {
            throw new ParticipantLimitReached;
        }

        if ((int) $group->activeMembers()->sum('share_units') + $units > ShareFraction::TOTAL_UNITS) {
            throw new GroupCapacityExceeded;
        }

        return $group->members()->create([
            'reservation_id' => $reservation->id,
            'season_id' => $group->season_id,
            'share_units' => $units,
            'started_at' => now(),
            'started_by_user_id' => $actor->user->id,
        ])->refresh();
    }

    private function end(ActorContext $actor, GroupMember $member, MemberEndReason $why): void
    {
        $member->update(['ended_at' => now(), 'ended_by_user_id' => $actor->user->id, 'end_reason' => $why]);
    }

    private function activeAssignment(CowGroup $group): ?GroupCowAssignment
    {
        return $group->assignments()->whereNull('ended_at')->first();
    }

    private function endAssignment(ActorContext $actor, GroupCowAssignment $assignment, string $why): void
    {
        $assignment->update(['ended_at' => now(), 'ended_by_user_id' => $actor->user->id, 'end_reason' => $why]);
    }

    private function lockActiveMember(GroupMember $member): GroupMember
    {
        SeasonGuard::lockOpen($member->season_id);
        $this->lockReservation($member->reservation_id);
        $member = GroupMember::query()->findOrFail($member->id);

        return $member->ended_at === null ? $member : throw new StaleVersion;
    }

    private function lockReservation(int $id): Reservation
    {
        return Reservation::query()->lockForUpdate()->findOrFail($id);
    }

    private function lockOpenGroup(int $id): CowGroup
    {
        $group = $this->lockGroups($id)->sole();

        return $group->isOpen() ? $group : throw new GroupClosed;
    }

    /** @return Collection<int, CowGroup> */
    private function lockGroups(int ...$ids): Collection
    {
        return CowGroup::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }
}
