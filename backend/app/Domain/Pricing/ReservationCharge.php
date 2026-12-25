<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

/** What a customer owes for one reservation. Each part is rounded on its own (D-16). */
final readonly class ReservationCharge
{
    public function __construct(public ChargeResult $cowShare, public ChargeResult $slaughterFee) {}

    /** Final only when both parts are (D-19). */
    public function total(): ChargeResult
    {
        if ($this->cowShare->amount !== null && $this->slaughterFee->amount !== null) {
            return ChargeResult::finalized($this->cowShare->amount->plus($this->slaughterFee->amount));
        }

        return ChargeResult::notFinalized(...$this->cowShare->reasons, ...$this->slaughterFee->reasons);
    }

    /** @return array<string, array{amount: ?int, reasons: list<string>}> */
    public function toArray(): array
    {
        return [
            'cow_share' => $this->cowShare->toArray(),
            'slaughter_fee' => $this->slaughterFee->toArray(),
            'total' => $this->total()->toArray(),
        ];
    }
}
