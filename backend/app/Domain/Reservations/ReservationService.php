<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Domain\Audit\AuditService;
use App\Domain\Customers\Customer;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonGuard;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\DetailsEditor;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\ShareFraction;
use App\Support\Text;

final readonly class ReservationService
{
    public const int MAX_BENEFICIARY = 150;

    public function __construct(private AuditService $audit, private GroupAllocationService $groups, private DetailsEditor $details) {}

    /** Needs no price, weight, group or cow (FR-03). */
    public function create(
        ActorContext $actor,
        Season $season,
        Customer $customer,
        ShareFraction $share,
        ?string $beneficiaryName = null,
        ?string $notes = null,
    ): Reservation {
        $actor->assertActive();
        $beneficiaryName = Text::optional($beneficiaryName, 'beneficiary_name', self::MAX_BENEFICIARY);
        $notes = Text::optional($notes, 'notes', Text::MAX_NOTES);

        return Transactions::run(function () use ($actor, $season, $customer, $share, $beneficiaryName, $notes): Reservation {
            SeasonGuard::lockOpen($season->id);
            $reservation = Reservation::create([
                'season_id' => $season->id,
                'customer_id' => $customer->id,
                'beneficiary_name' => $beneficiaryName,
                'notes' => $notes,
                ...self::shareColumns($share),
            ])->refresh();
            $this->audit->record($actor, 'reservation.created', 'reservation', $reservation->id, after: [
                'season_id' => $season->id, 'customer_id' => $customer->id, 'share' => (string) $share, 'beneficiary_name' => $beneficiaryName,
            ]);

            return $reservation;
        });
    }

    /** Also of a cancelled reservation. */
    public function updateDetails(ActorContext $actor, Reservation $reservation, ?string $beneficiaryName, ?string $notes, int $expectedVersion): Reservation
    {
        $actor->assertActive();
        $values = [
            'beneficiary_name' => Text::optional($beneficiaryName, 'beneficiary_name', self::MAX_BENEFICIARY),
            'notes' => Text::optional($notes, 'notes', Text::MAX_NOTES),
        ];

        return Transactions::run(function () use ($actor, $reservation, $values, $expectedVersion): Reservation {
            SeasonGuard::lockOpen($reservation->season_id);

            return $this->details->save($actor, 'reservation', Reservation::query()->lockForUpdate()->findOrFail($reservation->id), $values, $expectedVersion);
        });
    }

    /** If the reservation is in a group, the new share must fit there; otherwise nothing changes. */
    public function changeShare(ActorContext $actor, Reservation $reservation, ShareFraction $share, string $reason): Reservation
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $reservation, $share, $reason): Reservation {
            $reservation = $this->lockActive($reservation);
            $before = $reservation->share();

            if ($before->equals($share)) {
                return $reservation;
            }

            $this->groups->resizeMembership($actor, $reservation, $share);
            $reservation->update([...self::shareColumns($share), 'version' => $reservation->version + 1]);
            $this->audit->record($actor, 'reservation.share_changed', 'reservation', $reservation->id,
                ['share' => (string) $before], ['share' => (string) $share], $reason);

            return $reservation->refresh();
        });
    }

    /** Possible at any time while the season is open, also in a closed group (D-26). It frees the place and moves no money (D-13). */
    public function cancel(ActorContext $actor, Reservation $reservation, string $reason): Reservation
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $reservation, $reason): Reservation {
            $reservation = $this->lockActive($reservation);
            $this->groups->endForCancellation($actor, $reservation);
            $reservation->update([
                'status' => ReservationStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor->user->id,
                'cancel_reason' => $reason,
                'version' => $reservation->version + 1,
            ]);
            $this->audit->record($actor, 'reservation.cancelled', 'reservation', $reservation->id, reason: $reason);

            return $reservation->refresh();
        });
    }

    private function lockActive(Reservation $reservation): Reservation
    {
        SeasonGuard::lockOpen($reservation->season_id);
        $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

        return $reservation->isActive() ? $reservation : throw new ReservationNotActive;
    }

    /** @return array{share_numerator: int, share_denominator: int, share_units: int} */
    private static function shareColumns(ShareFraction $share): array
    {
        return ['share_numerator' => $share->numerator, 'share_denominator' => $share->denominator, 'share_units' => $share->units()];
    }
}
