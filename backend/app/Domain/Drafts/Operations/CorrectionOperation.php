<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasSplit;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Farms\Farm;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationLines;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Exceptions\CannotReverseReversal;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinanceLocks;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\TransactionType;
use App\Domain\Finance\TransferData;
use App\Domain\Shared\ActorContext;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

class CorrectionOperation extends Operation implements HasSplit
{
    public function fields(Answers $a): array
    {
        $tx = $this->original($a);
        $lines = fn (array $options) => new DraftField('lines', FieldKind::Lines, options: ['volatile' => true, 'also' => $this->reservationIds($a), ...$options]);

        return [
            new DraftField('transaction', FieldKind::Transaction, options: ['reversible' => true]),
            ...match ($tx?->type) {
                TransactionType::CustomerPayment => [
                    new DraftField('payer', FieldKind::Customer), ...self::movementFields(), $lines(['first' => $a->id('payer'), 'after' => ['payer']]),
                    new DraftField('paid_by_note', FieldKind::Text, false, ['max' => CustomerPaymentData::MAX_PAID_BY]),
                ],
                TransactionType::FarmPayment => [new DraftField('farm', FieldKind::Farm), ...self::movementFields(), $lines(['farm' => $a->id('farm') ?? 0, 'after' => ['farm']])],
                TransactionType::OtherOutflow => [
                    new DraftField('category', FieldKind::Category), ...self::movementFields(), new DraftField('purpose', FieldKind::Text),
                    new DraftField('payee', FieldKind::Text, false, ['max' => OtherOutflowData::MAX_PAYEE]),
                ],
                TransactionType::Transfer => [
                    new DraftField('account', FieldKind::Account), new DraftField('to_account', FieldKind::Account, options: ['except' => $a->id('account')]),
                    new DraftField('amount', FieldKind::Money), new DraftField('method', FieldKind::Method, false), new DraftField('purpose', FieldKind::Text, false),
                ],
                TransactionType::CustomerRefund => [...self::movementFields(), new DraftField('purpose', FieldKind::Text)],
                default => [],
            },
            self::reason(),
            ...self::movementDetails(),
        ];
    }

    /** Everything starts as it is now, so only what was wrong has to be answered. */
    public function prefill(Answers $a): array
    {
        $tx = $this->original($a);
        if ($tx === null) {
            return [];
        }
        $allocations = $this->allocations($tx);
        // One record that got everything keeps getting everything, also when the amount is what was wrong.
        $allOnOne = $allocations->count() === 1 && $tx->unallocated()->isZero();

        return [
            'payer' => $tx->customer_id,
            'farm' => $tx->farm_id,
            'category' => $tx->outflow_category?->value,
            'amount' => $tx->amount->piasters,
            'method' => $tx->method?->value,
            'account' => $tx->account_id,
            'to_account' => $tx->to_account_id,
            'date' => $tx->occurred_on->toDateString(),
            'external_ref' => $tx->external_ref,
            'paid_by_note' => $tx->paid_by_note,
            'payee' => $tx->payee_text,
            'purpose' => $tx->reason,
            // Another customer: it is asked again what the money is for.
            ...($a->has('payer') && $a->id('payer') !== $tx->customer_id ? [] : ['lines' => array_values($allocations->map(fn (PaymentAllocation $p) => [...Answers::ofTarget($p->target()), 'amount' => $allOnOne ? null : $p->amount->piasters])->all())]),
        ];
    }

    public function lock(Answers $a): void
    {
        $tx = $this->original($a);
        $locks = FinanceLocks::in(self::season($a)->id);
        ($tx === null ? $locks : $locks->transaction($tx))->take();
    }

    /** Where the money is now: someone may have put it elsewhere after the card was shown. */
    public function basis(Answers $a): ?string
    {
        $tx = $this->original($a);

        return $tx === null ? null : self::fingerprint([$tx->isReversed(), ...$this->allocations($tx)->map(fn (PaymentAllocation $p) => [...Answers::ofTarget($p->target()), $p->amount->piasters])]);
    }

    /** @return list<AllocationLine> */
    public function split(Answers $a): array
    {
        return AllocationLines::resolve(self::need($a->money('amount')), $a->lines('lines') ?? []);
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $tx = self::need($this->original($a));
        [$season, $movement, $purpose] = [self::season($a), self::movement($a), $a->text('purpose')];
        $data = match ($tx->type) {
            TransactionType::CustomerPayment => new CustomerPaymentData($season, $this->tools->draftCustomers->settle($actor, self::need($a->customer('payer'))),
                $movement, $this->split($a), $a->text('paid_by_note')),
            TransactionType::FarmPayment => new FarmPaymentData($season, self::record($a, 'farm', Farm::class), $movement, $this->split($a)),
            TransactionType::OtherOutflow => new OtherOutflowData($season, self::need($a->category()), $movement, (string) $purpose, $a->text('payee')),
            TransactionType::Transfer => new TransferData($season, $movement, self::record($a, 'to_account', FinancialAccount::class), $purpose),
            TransactionType::CustomerRefund => $this->refund($tx, $movement, (string) $purpose),
            TransactionType::Reversal => throw new CannotReverseReversal,
        };

        return new Posted([$this->tools->corrections->correct($actor, $tx, $data, (string) $a->text('reason'), PostingService::key($draft)), $tx]);
    }

    /** Whose money was refunded stays the same. */
    private function refund(FinancialTransaction $tx, Movement $movement, string $purpose): RefundData
    {
        $reservation = $this->allocations($tx)->first()?->reservation;

        return $reservation === null
            ? RefundData::forCredit($tx->season, self::need($tx->customer), $movement, $purpose)
            : RefundData::forReservation($reservation, $movement, $purpose);
    }

    private function original(Answers $a): ?FinancialTransaction
    {
        return $a->record('transaction', FinancialTransaction::class);
    }

    /** @return Collection<int, PaymentAllocation> */
    private function allocations(FinancialTransaction $tx): Collection
    {
        return $tx->activeAllocations()->with(['reservation', 'farmOrder', 'installment'])->orderBy('id')->get();
    }

    /** @return list<int> also a cancelled reservation may keep the money it already had (A-24) */
    private function reservationIds(Answers $a): array
    {
        $tx = $this->original($a);

        return $tx === null ? [] : array_values($tx->activeAllocations()->whereNotNull('reservation_id')->pluck('reservation_id')->all());
    }
}
