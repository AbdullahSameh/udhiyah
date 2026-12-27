<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Seasons\Season;
use Carbon\CarbonImmutable;

/** Null means all of them. */
final readonly class CashFlowFilter
{
    public function __construct(
        public ?Season $season = null,
        /** Both dates are included. */
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?FinancialAccount $account = null,
        public ?PaymentMethod $method = null,
        public ?Customer $customer = null,
        public ?Farm $farm = null,
        /** When it was recorded, whatever its date is. The first moment isn't included, the last one is. */
        public ?CarbonImmutable $recordedAfter = null,
        public ?CarbonImmutable $recordedUntil = null,
    ) {}
}
