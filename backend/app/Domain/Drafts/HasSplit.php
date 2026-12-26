<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Finance\AllocationLine;

/** An operation that puts money on reservations or orders. */
interface HasSplit
{
    /**
     * Exactly what will be saved. Needs the amount.
     *
     * @return list<AllocationLine>
     */
    public function split(Answers $answers): array;
}
