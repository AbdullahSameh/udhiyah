<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Pricing\PricingOverrides;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every balance, worked out from the posted transactions and their active allocations (D-08). It never writes.
 * A reversed transaction needs no special case: its reversal has the same amounts the other way.
 */
final readonly class BalanceService
{
    private const string IN_IS_PLUS = "CASE WHEN t.direction = 'in' THEN 1 ELSE -1 END";

    private const string OUT_IS_PLUS = "CASE WHEN t.direction = 'out' THEN 1 ELSE -1 END";

    public function __construct(private ChargeCalculator $calculator) {}

    public function reservationNetPaid(Reservation $reservation): Money
    {
        return $this->netPaidByReservation([$reservation->id])[$reservation->id];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, Money> by reservation id, 0 when nothing was paid
     */
    public function netPaidByReservation(array $ids): array
    {
        return $this->perId($ids, $this->allocated(self::IN_IS_PLUS)
            ->whereIn('a.reservation_id', $ids)->groupBy('a.reservation_id')->addSelect('a.reservation_id as id'));
    }

    /**
     * Adds an integer column net_paid, for tables.
     *
     * @param  Builder<Reservation>  $query
     * @return Builder<Reservation>
     */
    public function selectNetPaid(Builder $query): Builder
    {
        return $query->addSelect(['net_paid' => $this->allocated(self::IN_IS_PLUS)->whereColumn('a.reservation_id', 'reservations.id')]);
    }

    /** Of a reservation read with selectNetPaid(), so a table needs no query per row. */
    public function ofRow(Reservation $row): ReservationBalance
    {
        return new ReservationBalance($row, $this->calculator->reservationCharge($row), Money::fromPiasters((int) $row->getAttribute('net_paid')), $row->kept_amount);
    }

    /** Paid, not refunded and not kept: what can still be refunded or moved. */
    public function available(Reservation $reservation): Money
    {
        $kept = Reservation::query()->findOrFail($reservation->id, ['id', 'kept_amount'])->kept_amount;

        return $this->reservationNetPaid($reservation)->minus($kept);
    }

    public function reservation(Reservation $reservation): ReservationBalance
    {
        return $this->reservations(collect([$reservation]))[0];
    }

    /**
     * Load ChargeCalculator::RESERVATION_RELATIONS first when there are many.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return list<ReservationBalance>
     */
    public function reservations(Collection $reservations): array
    {
        $paid = $this->netPaidByReservation(array_values($reservations->map(fn (Reservation $r) => $r->id)->all()));

        return array_values($reservations->map(fn (Reservation $r) => new ReservationBalance(
            $r,
            $this->calculator->reservationCharge($r),
            $paid[$r->id],
            $r->kept_amount,
        ))->all());
    }

    public function customer(Customer $customer, Season $season): CustomerSummary
    {
        $reservations = Reservation::query()
            ->where(['customer_id' => $customer->id, 'season_id' => $season->id])
            ->with(ChargeCalculator::RESERVATION_RELATIONS)
            ->orderBy('id')
            ->get();

        return new CustomerSummary($this->reservations($reservations), $this->customerCredit($customer->id, $season->id));
    }

    /** Paid by the customer in this season but not put on any reservation (A-20). */
    public function customerCredit(int $customerId, int $seasonId): Money
    {
        return $this->perId([$customerId], $this->unallocated('customer_id', self::IN_IS_PLUS, $seasonId)->where('t.customer_id', $customerId))[$customerId];
    }

    /** @return array<int, Money> by customer id, only customers who paid something this season */
    public function customerCredits(int $seasonId): array
    {
        return $this->perId([], $this->unallocated('customer_id', self::IN_IS_PLUS, $seasonId));
    }

    public function farmOrderPaid(FarmOrder $order): Money
    {
        return $this->paidByFarmOrder([$order->id])[$order->id];
    }

    /**
     * Money on an order and on its installments.
     *
     * @param  list<int>  $ids
     * @return array<int, Money> by order id, 0 when nothing was paid
     */
    public function paidByFarmOrder(array $ids): array
    {
        return $this->perId($ids, $this->allocated(self::OUT_IS_PLUS)
            ->leftJoin('farm_installments as i', 'i.id', '=', 'a.farm_installment_id')
            ->whereIn(DB::raw('coalesce(a.farm_order_id, i.farm_order_id)'), $ids)
            ->groupByRaw('coalesce(a.farm_order_id, i.farm_order_id)')
            ->selectRaw('coalesce(a.farm_order_id, i.farm_order_id) as id'));
    }

    public function farmOrder(FarmOrder $order, ?PricingOverrides $overrides = null): FarmOrderBalance
    {
        return new FarmOrderBalance($order, $this->calculator->farmOrderPayable($order, $overrides), $this->farmOrderPaid($order));
    }

    /**
     * Load registeredCows first when there are many.
     *
     * @param  Collection<int, FarmOrder>  $orders
     * @return list<FarmOrderBalance>
     */
    public function farmOrders(Collection $orders): array
    {
        $paid = $this->paidByFarmOrder(array_values($orders->map(fn (FarmOrder $o) => $o->id)->all()));

        $prices = PricingOverrides::currentFarmPrices($orders->map(fn (FarmOrder $o) => $o->season_id)->unique()->all());

        return array_values($orders->map(fn (FarmOrder $o) => new FarmOrderBalance($o, $this->calculator->farmOrderPayable($o, $prices), $paid[$o->id]))->all());
    }

    public function farm(Farm $farm, Season $season): FarmSummary
    {
        $orders = FarmOrder::query()
            ->where(['farm_id' => $farm->id, 'season_id' => $season->id])
            ->with('registeredCows')
            ->orderBy('id')
            ->get();

        return new FarmSummary($this->farmOrders($orders), $this->farmUnallocated($farm->id, $season->id));
    }

    /** Paid to the farm in this season but not put on any order, so it never disappears from view. */
    public function farmUnallocated(int $farmId, int $seasonId): Money
    {
        return $this->perId([$farmId], $this->unallocated('farm_id', self::OUT_IS_PLUS, $seasonId)->where('t.farm_id', $farmId))[$farmId];
    }

    /** @return array<int, Money> by farm id, only farms that were paid something this season */
    public function farmsUnallocated(int $seasonId): array
    {
        return $this->perId([], $this->unallocated('farm_id', self::OUT_IS_PLUS, $seasonId));
    }

    public function installmentPaid(FarmInstallment $installment): Money
    {
        return $this->paidByInstallment([$installment->id])[$installment->id];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, Money> by installment id, 0 when nothing was paid
     */
    public function paidByInstallment(array $ids): array
    {
        return $this->perId($ids, $this->allocated(self::OUT_IS_PLUS)
            ->whereIn('a.farm_installment_id', $ids)->groupBy('a.farm_installment_id')->addSelect('a.farm_installment_id as id'));
    }

    /**
     * @param  Collection<int, FarmInstallment>  $installments
     * @return list<InstallmentBalance>
     */
    public function installments(Collection $installments): array
    {
        $paid = $this->paidByInstallment(array_values($installments->map(fn (FarmInstallment $i) => $i->id)->all()));

        return array_values($installments->map(fn (FarmInstallment $i) => new InstallmentBalance($i, $paid[$i->id]))->all());
    }

    public function account(FinancialAccount $account): Money
    {
        return $this->accounts([$account->id])[$account->id];
    }

    /**
     * Across all seasons: an account isn't emptied between them.
     *
     * @param  list<int>  $ids
     * @return array<int, Money> by account id
     */
    public function accounts(array $ids): array
    {
        return $this->perId($ids, DB::table('financial_accounts as f')
            ->leftJoin('financial_transactions as t', fn ($join) => $join->on('t.account_id', '=', 'f.id')->orOn('t.to_account_id', '=', 'f.id'))
            ->whereIn('f.id', $ids)
            ->groupBy('f.id')
            ->selectRaw("f.id, (f.opening_balance + coalesce(sum(CASE WHEN t.direction = 'in' OR t.to_account_id = f.id THEN t.amount ELSE -t.amount END), 0))::bigint as piasters"));
    }

    /** Sum of active allocations, as piasters. */
    private function allocated(string $sign): QueryBuilder
    {
        return DB::table('payment_allocations as a')
            ->join('financial_transactions as t', 't.id', '=', 'a.transaction_id')
            ->where('a.status', AllocationStatus::Active->value)
            ->selectRaw("coalesce(sum(a.amount * {$sign}), 0)::bigint as piasters");
    }

    /** What transactions of a customer or farm don't cover yet, as piasters per party. */
    private function unallocated(string $party, string $sign, int $seasonId): QueryBuilder
    {
        return DB::table('financial_transactions as t')
            ->where('t.season_id', $seasonId)
            ->whereNotNull("t.{$party}")
            ->groupBy("t.{$party}")
            ->selectRaw("t.{$party} as id")
            ->selectRaw("sum({$sign} * (t.amount - coalesce((SELECT sum(a.amount) FROM payment_allocations a WHERE a.transaction_id = t.id AND a.status = 'active'), 0)))::bigint as piasters");
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, Money> every id in $ids, and every id the query found
     */
    private function perId(array $ids, QueryBuilder $query): array
    {
        $found = $query->pluck('piasters', 'id')->map(fn (int $piasters) => Money::fromPiasters($piasters))->all();

        return array_replace(array_fill_keys($ids, Money::zero()), $found);
    }
}
