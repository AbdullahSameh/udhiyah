<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;

class ReservationDetailsOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('reservation', FieldKind::Reservation, options: ['status' => 'any']),
            new DraftField('beneficiary', FieldKind::Text, false, ['max' => ReservationService::MAX_BENEFICIARY, 'volatile' => true]),
            new DraftField('notes', FieldKind::Text, false, ['volatile' => true]),
        ];
    }

    public function prefill(Answers $a): array
    {
        $reservation = $a->record('reservation', Reservation::class);

        return $reservation === null ? [] : ['beneficiary' => $reservation->beneficiary_name, 'notes' => $reservation->notes];
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('reservation', Reservation::class));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->reservations->updateDetails($actor, self::record($a, 'reservation', Reservation::class), $a->text('beneficiary'), $a->text('notes'), self::expectedVersion($draft))]);
    }
}
