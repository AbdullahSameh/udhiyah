<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Shared\ActorContext;

/** Records money that moved. Each call needs an operation key and saves one transaction, however often it is repeated. */
final readonly class PaymentService
{
    public function __construct(private TransactionPoster $poster, private DuplicateDetector $duplicates) {}

    /** Needs no price or weight, and can cover reservations of several customers (AC-01, AC-18). */
    public function postCustomerPayment(ActorContext $actor, CustomerPaymentData $data, string $key, bool $acceptDuplicate = false): FinancialTransaction
    {
        return $this->post($actor, $data, $key, $acceptDuplicate);
    }

    public function postFarmPayment(ActorContext $actor, FarmPaymentData $data, string $key, bool $acceptDuplicate = false): FinancialTransaction
    {
        return $this->post($actor, $data, $key, $acceptDuplicate);
    }

    public function postOtherOutflow(ActorContext $actor, OtherOutflowData $data, string $key, bool $acceptDuplicate = false): FinancialTransaction
    {
        return $this->post($actor, $data, $key, $acceptDuplicate);
    }

    public function postTransfer(ActorContext $actor, TransferData $data, string $key): FinancialTransaction
    {
        return $this->post($actor, $data, $key, acceptDuplicate: true);
    }

    private function post(ActorContext $actor, PostingData $data, string $key, bool $acceptDuplicate): FinancialTransaction
    {
        $actor->assertActive();
        [$columns, $lines] = [$data->columns(), $data->lines()];

        return $this->poster->once($key, $columns, $lines, function (string $key) use ($actor, $data, $columns, $lines, $acceptDuplicate): FinancialTransaction {
            FinanceLocks::forPosting($columns, $lines)->take();
            if (! $acceptDuplicate) {
                $this->duplicates->assertNone($data);
            }

            return $this->poster->post($actor, $columns, $lines, $key);
        });
    }
}
