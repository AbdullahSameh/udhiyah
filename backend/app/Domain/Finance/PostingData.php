<?php

declare(strict_types=1);

namespace App\Domain\Finance;

/** What a user enters for one transaction. Reading the columns cleans and checks the texts and the amount. */
interface PostingData
{
    /** @return array<string, mixed> columns of financial_transactions, always with season_id, type, direction, amount and account_id */
    public function columns(): array;

    /** @return list<AllocationLine> */
    public function lines(): array;
}
