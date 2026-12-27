<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Customers\Customer;
use App\Domain\Finance\FinancialTransaction;

/** What the team is told about one operation. */
final readonly class Notice
{
    public function __construct(
        public string $text,
        public bool $isLoud,
        /** The record it is about, when it has a reference. */
        public ?string $reference = null,
        public ?Customer $customer = null,
        /** The payment or other transaction that counts now. */
        public ?FinancialTransaction $about = null,
        /** The transaction that was corrected or reversed: its notice is answered. */
        public ?FinancialTransaction $original = null,
    ) {}
}
