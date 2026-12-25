<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Customers\Customer;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonGuard;

/**
 * The rows a money operation locks, always taken in the same order: season, accounts, customers, reservations,
 * transactions, farm season prices, farm orders. Two people working at once then wait for each other instead of deadlocking.
 */
final class FinanceLocks
{
    /** @var list<int> */
    private array $accounts = [];

    /** @var list<int> */
    private array $customers = [];

    /** @var list<int> */
    private array $reservations = [];

    /** @var list<int> */
    private array $transactions = [];

    /** @var list<int> */
    private array $farms = [];

    /** @var list<int> */
    private array $farmOrders = [];

    private function __construct(private readonly int $seasonId) {}

    public static function in(int $seasonId): self
    {
        return new self($seasonId);
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  list<AllocationLine>  $lines
     */
    public static function forPosting(array $columns, array $lines): self
    {
        return self::in($columns['season_id'])->posting($columns, $lines);
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  list<AllocationLine>  $lines
     */
    public function posting(array $columns, array $lines): self
    {
        array_push($this->accounts, ...self::ids($columns, 'account_id', 'to_account_id'));
        array_push($this->customers, ...self::ids($columns, 'customer_id'));
        array_push($this->farms, ...self::ids($columns, 'farm_id'));
        foreach ($lines as $line) {
            $this->target($line->target);
        }

        return $this;
    }

    public function target(Reservation|FarmOrder|FarmInstallment $target): self
    {
        match (true) {
            $target instanceof Reservation => $this->reservations[] = $target->id,
            $target instanceof FarmOrder => $this->farmOrders[] = $target->id,
            $target instanceof FarmInstallment => $this->farmOrders[] = $target->farm_order_id,
        };

        return $this;
    }

    /** An existing transaction and whoever it belongs to. */
    public function transaction(FinancialTransaction $tx): self
    {
        $this->transactions[] = $tx->id;

        return $this->posting(['customer_id' => $tx->customer_id, 'farm_id' => $tx->farm_id], []);
    }

    /** What an existing allocation points to. */
    public function allocation(PaymentAllocation $allocation): self
    {
        return $this->target($allocation->target());
    }

    /** Call it first inside the transaction. Throws SeasonClosed when the season is closed. */
    public function take(): void
    {
        SeasonGuard::lockOpen($this->seasonId);
        FinancialAccount::query()->whereIn('id', $this->accounts)->orderBy('id')->sharedLock()->get(['id']);
        Customer::query()->whereIn('id', $this->customers)->orderBy('id')->lockForUpdate()->get(['id']);
        Reservation::query()->whereIn('id', $this->reservations)->orderBy('id')->lockForUpdate()->get(['id']);
        FinancialTransaction::query()->whereIn('id', $this->transactions)->orderBy('id')->lockForUpdate()->get(['id']);
        FarmSeasonPrice::query()->where('season_id', $this->seasonId)->whereIn('farm_id', $this->farms)->orderBy('id')->lockForUpdate()->get(['id']);
        FarmOrder::query()->whereIn('id', $this->farmOrders)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return list<int>
     */
    private static function ids(array $columns, string ...$names): array
    {
        return array_values(array_filter(array_map(fn (string $name) => $columns[$name] ?? null, $names)));
    }
}
