<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Support\Money;

/** What is still open in a season. Amounts that aren't final are counted, never guessed. */
final readonly class SeasonReview
{
    public function __construct(
        public int $reservationsNotFinal,
        public int $customersOwing,
        public Money $customerRemaining,
        /** Paid too much on active reservations. */
        public Money $customerOverpaid,
        /** On no reservation, or left on a cancelled one. */
        public Money $customerCredit,
        public int $ordersNotFinal,
        public Money $farmRemaining,
        public Money $farmOverpaid,
        public Money $farmUnallocated,
        public bool $sellingPriceMissing,
        public bool $slaughterFeeMissing,
        /** Farms with an order but no price. */
        public int $farmPricesMissing,
        /** Started for this season and neither saved nor cancelled. */
        public int $unfinishedDrafts,
    ) {}
}
