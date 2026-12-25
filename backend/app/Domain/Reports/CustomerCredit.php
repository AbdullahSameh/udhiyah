<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Customers\Customer;
use App\Support\Money;

/** Money a customer paid that is on no reservation. */
final readonly class CustomerCredit
{
    public function __construct(public Customer $customer, public Money $amount) {}
}
