<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmOrderCounts;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\CustomerSummary;
use App\Domain\Finance\FarmOrderBalance;
use App\Domain\Finance\FarmSummary;
use App\Domain\Finance\InstallmentBalance;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupFill;
use App\Domain\Pricing\AllocationSplit;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Pricing\PricingOverrides;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Support\Money;
use App\Support\ShareFraction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** The reports of FR-08, worked out from current data. It never writes, and it has no formulas of its own. */
final readonly class ReportService
{
    public function __construct(private BalanceService $balances, private ChargeCalculator $calculator) {}

    public function overview(Season $season): SeasonOverview
    {
        $reservations = Reservation::query()->where('season_id', $season->id)->withExists('activeMembership')->get();
        [$active, $cancelled] = $reservations->partition(fn (Reservation $r) => $r->isActive());
        $groups = CowGroup::query()->where('season_id', $season->id)->with(['activeMembers', 'activeCow'])->get();
        $full = $groups->filter(fn (CowGroup $g) => GroupFill::of($g->activeMembers->count(), (int) $g->activeMembers->sum('share_units')) === GroupFill::Full);
        $orders = FarmOrder::query()->where('season_id', $season->id)->with('farm')->withCount('registeredCows')->get();

        return new SeasonOverview(
            activeReservations: $active->count(),
            cancelledReservations: $cancelled->count(),
            withoutGroup: $active->reject(fn (Reservation $r) => (bool) $r->getAttribute('active_membership_exists'))->count(),
            bookedUnits: (int) $active->sum('share_units'),
            fullGroups: $full->count(),
            groupsWithRoom: $groups->count() - $full->count(),
            groupsWaitingForCow: $groups->filter(fn (CowGroup $g) => $g->activeMembers->isNotEmpty() && $g->activeCow === null)->count(),
            farms: array_values($orders->groupBy('farm_id')->map(function ($orders): FarmCows {
                [$agreed, $registered] = [(int) $orders->sum('agreed_count'), (int) $orders->sum('registered_cows_count')];

                return new FarmCows($orders->firstOrFail()->farm, new FarmOrderCounts($agreed, $registered, $agreed - $registered));
            })->sortBy(fn (FarmCows $f) => $f->farm->name)->all()),
        );
    }

    /** @return list<int> reservations that aren't fully paid, of one season or of all; one without a final amount isn't among them */
    public function owingReservationIds(?int $seasonId): array
    {
        $seasons = Season::query()->when($seasonId !== null, fn (Builder $query) => $query->whereKey($seasonId))->get();

        return array_values($seasons
            ->flatMap(fn (Season $season) => $this->customerBalances($season)->owing())
            ->map(fn (ReservationBalance $b) => $b->reservation->id)->all());
    }

    public function customerBalances(Season $season, ?Customer $customer = null): CustomerBalancesReport
    {
        $reservations = Reservation::query()
            ->where('season_id', $season->id)
            ->when($customer !== null, fn (Builder $query) => $query->where('customer_id', $customer?->id))
            ->with(['customer', ...ChargeCalculator::RESERVATION_RELATIONS])
            ->orderBy('id')
            ->get();
        $rows = array_filter($this->balances->reservations($reservations), fn (ReservationBalance $b) => $b->reservation->isActive() || ! $b->netPaid->isZero());

        $credits = $customer === null ? $this->balances->customerCredits($season->id) : [$customer->id => $this->balances->customerCredit($customer->id, $season->id)];
        $credits = array_filter($credits, fn (Money $credit) => ! $credit->isZero());
        $payers = Customer::query()->whereKey(array_keys($credits))->orderBy('id')->get();

        return new CustomerBalancesReport(
            new CustomerSummary(array_values($rows), Money::sum($credits)),
            array_values($payers->map(fn (Customer $payer) => new CustomerCredit($payer, $credits[$payer->id]))->all()),
        );
    }

    public function farmAccounts(Season $season, ?Farm $farm = null): FarmAccountsReport
    {
        $ofFarm = fn (Builder $query) => $query->when($farm !== null, fn (Builder $query) => $query->where('farm_id', $farm?->id));
        $orders = FarmOrder::query()->where('season_id', $season->id)->tap($ofFarm)->with('registeredCows')->orderBy('id')->get();
        $balances = collect($this->balances->farmOrders($orders))->groupBy(fn (FarmOrderBalance $b) => $b->order->farm_id);
        $unallocated = array_filter($this->balances->farmsUnallocated($season->id), fn (Money $amount) => ! $amount->isZero());
        $farms = Farm::query()
            ->whereKey($farm === null ? [...$balances->keys(), ...array_keys($unallocated)] : [$farm->id])
            ->orderBy('name')
            ->get();

        return new FarmAccountsReport(
            array_values($farms->map(fn (Farm $f) => new FarmAccount($f, new FarmSummary(
                array_values($balances->get($f->id)?->all() ?? []),
                $unallocated[$f->id] ?? Money::zero(),
            )))->all()),
            $this->upcomingInstallments($season, $ofFarm),
        );
    }

    public function seasonResult(Season $season): SeasonResult
    {
        $cows = Cow::query()
            ->where('season_id', $season->id)
            ->whereNull('removed_at')
            ->with(['season', 'farm', 'order', 'activeAssignment.group' => ['season', 'activeMembers', 'activeCow']])
            ->orderBy('id')
            ->get();
        $prices = PricingOverrides::currentFarmPrices([$season->id]);
        /** @var list<AllocationSplit> $cowSplits */
        $cowSplits = [];
        /** @var list<AllocationSplit> $feeSplits */
        $feeSplits = [];
        $trades = [];
        foreach ($cows as $cow) {
            $group = $cow->activeAssignment?->group;
            $split = $group === null ? null : $this->calculator->groupSplit($group);
            $trades[] = $this->trade($cow, $group, $split?->cow, $prices);
            $cowSplits[] = $split?->cow;
            $feeSplits[] = $split?->fee;
        }
        [$cowSplits, $feeSplits] = [array_filter($cowSplits), array_filter($feeSplits)];
        $customers = $this->customerBalances($season)->summary;
        $cashFlow = $this->cashFlow(new CashFlowFilter($season));

        return new SeasonResult(
            cows: $trades,
            feesCharged: $customers->slaughterFee(),
            unallocatedFee: Money::sum(array_map(fn (AllocationSplit $s) => $s->open, $feeSplits)),
            butcherPaid: $cashFlow->slaughtering,
            otherOutflows: $cashFlow->otherOutflows,
            cowRounding: Money::sum(array_map(fn (AllocationSplit $s) => $s->rounding, $cowSplits)),
            feeRounding: Money::sum(array_map(fn (AllocationSplit $s) => $s->rounding, $feeSplits)),
            keptAmounts: $customers->kept(),
            farms: $this->farmAccounts($season),
            reservationsNotFinal: $customers->notFinalCount(),
        );
    }

    /** A reversal counts as minus the kind of transaction it reverses. */
    public function cashFlow(CashFlowFilter $filter): CashFlow
    {
        $lines = DB::table('financial_transactions as t')
            ->leftJoin('financial_transactions as original', 'original.id', '=', 't.reverses_tx_id')
            ->when($filter->season, fn (QueryBuilder $query, Season $season) => $query->where('t.season_id', $season->id))
            ->when($filter->from, fn (QueryBuilder $query, $from) => $query->where('t.occurred_on', '>=', $from->toDateString()))
            ->when($filter->to, fn (QueryBuilder $query, $to) => $query->where('t.occurred_on', '<=', $to->toDateString()))
            ->when($filter->account, fn (QueryBuilder $query, $account) => $query->where('t.account_id', $account->id))
            ->when($filter->method, fn (QueryBuilder $query, $method) => $query->where('t.method', $method->value))
            ->when($filter->customer, fn (QueryBuilder $query, Customer $customer) => $query->where('t.customer_id', $customer->id))
            ->when($filter->farm, fn (QueryBuilder $query, Farm $farm) => $query->where('t.farm_id', $farm->id))
            ->when($filter->recordedAfter !== null || $filter->recordedUntil !== null, fn (QueryBuilder $query) => $query
                ->whereIn('t.id', self::recorded($filter->recordedAfter, $filter->recordedUntil)->select('entity_id')))
            ->groupByRaw('1')
            ->selectRaw("concat_ws(':', coalesce(original.type, t.type), t.outflow_category) as line")
            ->selectRaw('sum(CASE WHEN t.reverses_tx_id IS NULL THEN t.amount ELSE -t.amount END)::bigint as piasters')
            ->pluck('piasters', 'line');
        $line = fn (TransactionType $type, ?OutflowCategory $category = null): Money => Money::fromPiasters(
            (int) $lines->get(implode(':', array_filter([$type->value, $category?->value])), 0),
        );

        return new CashFlow(
            customerPayments: $line(TransactionType::CustomerPayment),
            customerRefunds: $line(TransactionType::CustomerRefund),
            farmPayments: $line(TransactionType::FarmPayment),
            slaughtering: $line(TransactionType::OtherOutflow, OutflowCategory::Slaughtering),
            otherOutflows: $line(TransactionType::OtherOutflow, OutflowCategory::Other),
        );
    }

    /**
     * What was recorded after the first moment, until and with the last one.
     *
     * @param  list<string>  $notCounted  actions of the log that aren't an operation by themselves
     */
    public function activity(CarbonImmutable $after, CarbonImmutable $until, array $notCounted): TeamActivity
    {
        $log = DB::table('audit_logs')->where('created_at', '>', $after)->where('created_at', '<=', $until);
        $count = fn (string ...$actions): int => (clone $log)->whereIn('action', $actions)->distinct()->count('operation_id');
        $byUser = (clone $log)->whereNotNull('operation_id')->whereNotNull('actor_user_id')->whereNotIn('action', $notCounted)
            ->groupBy('actor_user_id')->orderBy('actor_user_id')
            ->selectRaw('actor_user_id, count(DISTINCT operation_id) as operations')->pluck('operations', 'actor_user_id');
        $backDated = self::recorded($after, $until)
            ->join('financial_transactions as t', 't.id', '=', 'audit_logs.entity_id')
            ->whereNull('t.reverses_tx_id')->whereNull('t.correction_of_tx_id')
            ->whereRaw('t.occurred_on < (audit_logs.created_at AT TIME ZONE ?)::date', [config()->string('app.display_timezone')])
            ->distinct()->count('audit_logs.operation_id');

        return new TeamActivity(
            cashFlow: $this->cashFlow(new CashFlowFilter(recordedAfter: $after, recordedUntil: $until)),
            reservations: $count('reservation.created'),
            cancelledReservations: $count('reservation.cancelled'),
            corrections: $count('transaction.corrected', 'transaction.reversed'),
            backDated: $backDated,
            operationsByUser: $byUser->map(fn ($operations): int => (int) $operations)->all(),
        );
    }

    /** The entries about new transactions. By the clock of the log, so that amounts and numbers cover exactly the same period. */
    private static function recorded(?CarbonImmutable $after, ?CarbonImmutable $until): QueryBuilder
    {
        return DB::table('audit_logs')->where('audit_logs.entity_type', 'financial_transaction')
            ->where(fn (QueryBuilder $query) => $query->where('audit_logs.action', 'like', '%.posted')->orWhere('audit_logs.action', 'transaction.reversed'))
            ->when($after, fn (QueryBuilder $query, $after) => $query->where('audit_logs.created_at', '>', $after))
            ->when($until, fn (QueryBuilder $query, $until) => $query->where('audit_logs.created_at', '<=', $until));
    }

    private function trade(Cow $cow, ?CowGroup $group, ?AllocationSplit $split, PricingOverrides $prices): CowTrade
    {
        $kind = match (true) {
            $group === null => CowTradeKind::NoGroup,
            (int) $group->activeMembers->sum('share_units') === ShareFraction::TOTAL_UNITS => CowTradeKind::FullyBooked,
            default => CowTradeKind::PartlyBooked,
        };
        $selling = $this->calculator->cowSellingValue($cow, $prices);
        $purchase = $this->calculator->cowPurchaseValue($cow, $prices);

        return new CowTrade(
            $cow,
            $kind,
            $selling,
            $purchase,
            $kind === CowTradeKind::FullyBooked && $purchase->amount !== null ? $selling->amount?->minus($purchase->amount) : null,
            $split?->charged,
            $split?->open,
        );
    }

    /**
     * What is still to be paid of the plans. One without an amount stays until something is paid on it.
     *
     * @param  callable(Builder<FarmOrder>): mixed  $ofFarm
     * @return list<InstallmentBalance>
     */
    private function upcomingInstallments(Season $season, callable $ofFarm): array
    {
        $installments = FarmInstallment::query()
            ->where('season_id', $season->id)
            ->whereHas('order', fn (Builder $query) => $query->where('agreed_count', '>', 0)->tap($ofFarm))
            ->with('order.farm')
            ->orderByRaw('due_on ASC NULLS LAST')
            ->orderBy('farm_order_id')
            ->orderBy('seq')
            ->get();

        return array_values(array_filter(
            $this->balances->installments($installments),
            fn (InstallmentBalance $b) => $b->remaining() === null ? $b->paid->isZero() : ! $b->remaining()->isZero(),
        ));
    }
}
