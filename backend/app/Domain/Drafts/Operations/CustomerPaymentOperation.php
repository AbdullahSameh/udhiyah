<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasSplit;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationLines;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FinanceLocks;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Shared\ActorContext;
use Illuminate\Database\Eloquent\Collection;

class CustomerPaymentOperation extends Operation implements HasSplit
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('payer', FieldKind::Customer),
            ...self::movementFields(),
            new DraftField('lines', FieldKind::Lines, $this->reservations($a)->count() > 1, ['after' => ['payer'], 'first' => $this->payer($a)?->id]),
            new DraftField('paid_by_note', FieldKind::Text, false, ['max' => CustomerPaymentData::MAX_PAID_BY]),
            ...self::movementDetails(),
        ];
    }

    public function lock(Answers $a): void
    {
        $locks = FinanceLocks::in(self::season($a)->id)->posting(['account_id' => $a->id('account'), 'customer_id' => $this->payer($a)?->id], []);
        foreach ([...$this->reservations($a), ...array_column($a->lines('lines') ?? [], 'target')] as $target) {
            $locks->target($target);
        }
        $locks->take();
    }

    /** The exact split the card shows: another payment or a new price can change it. */
    public function basis(Answers $a): string
    {
        return self::fingerprint(array_map(fn (AllocationLine $l) => [$l->target->id, $l->amount->piasters], $this->split($a)));
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    /**
     * What the payment covers; the rest stays as credit (A-36). A line without an amount gets what the others leave,
     * but never more than what remains on its reservation. Without an answer the only active reservation gets it.
     *
     * @return list<AllocationLine>
     */
    public function split(Answers $a): array
    {
        $rows = $a->lines('lines');
        if ($rows === null) {
            $only = $this->reservations($a);
            $rows = $only->count() === 1 ? [['target' => $only->firstOrFail(), 'amount' => null]] : [];
        }
        $lines = [];
        foreach (AllocationLines::resolve(self::need($a->money('amount')), $rows) as $i => $line) {
            $remaining = $rows[$i]['amount'] === null && $line->target instanceof Reservation ? $this->tools->balances->reservation($line->target)->remaining() : null;
            $amount = $remaining !== null && $line->amount->exceeds($remaining) ? $remaining : $line->amount;
            if (! $amount->isZero()) {
                $lines[] = new AllocationLine($line->target, $amount);
            }
        }

        return $lines;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $lines = $this->split($a);
        $payer = $this->tools->draftCustomers->settle($actor, self::need($a->customer('payer')));
        $tx = $this->tools->payments->postCustomerPayment($actor, new CustomerPaymentData(self::season($a), $payer, self::movement($a), $lines, $a->text('paid_by_note')),
            PostingService::key($draft), $draft->accepts(DraftWarning::PossibleDuplicate));

        return new Posted([$tx, ...array_filter(array_map(fn (AllocationLine $l) => $l->target, $lines), fn ($target) => $target instanceof Reservation)]);
    }

    private function payer(Answers $a): ?Customer
    {
        $payer = $a->has('payer') ? $a->customer('payer') : null;

        return $payer === null ? null : $this->tools->draftCustomers->known($payer);
    }

    /** @return Collection<int, Reservation> the payer's active ones in this season */
    private function reservations(Answers $a): Collection
    {
        return Reservation::query()->where(['season_id' => $a->seasonId, 'customer_id' => $this->payer($a)?->id, 'status' => ReservationStatus::Active])->orderBy('id')->get();
    }
}
