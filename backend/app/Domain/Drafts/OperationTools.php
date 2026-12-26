<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Customers\CustomerService;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\RefundService;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;

/** The services the operations save with. */
final readonly class OperationTools
{
    public function __construct(
        public DraftCustomers $draftCustomers,
        public CustomerService $customers,
        public ReservationService $reservations,
        public PaymentService $payments,
        public RefundService $refunds,
        public AllocationService $allocations,
        public CorrectionService $corrections,
        public BalanceService $balances,
        public GroupAllocationService $groups,
        public FarmService $farms,
        public SeasonService $seasons,
    ) {}
}
