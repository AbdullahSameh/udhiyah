<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Finance\Exceptions\TransferToSameAccount;
use App\Domain\Seasons\Season;
use App\Domain\Shared\Reason;

/** Money moved between two of our own accounts. It is never income or an expense. */
final readonly class TransferData implements PostingData
{
    public function __construct(
        public Season $season,
        /** Its account is the one the money leaves. */
        public Movement $movement,
        public FinancialAccount $toAccount,
        public ?string $reason = null,
    ) {}

    public function columns(): array
    {
        if ($this->toAccount->is($this->movement->account)) {
            throw new TransferToSameAccount;
        }

        return [
            'season_id' => $this->season->id,
            'type' => TransactionType::Transfer,
            'direction' => Direction::Internal,
            'to_account_id' => $this->toAccount->id,
            'reason' => Reason::optional($this->reason),
            ...$this->movement->columns(methodRequired: false),
        ];
    }

    public function lines(): array
    {
        return [];
    }
}
