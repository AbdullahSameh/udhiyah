<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Domain\Audit\AuditService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\CustomerSummary;
use App\Domain\Finance\FarmSummary;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Pricing\PricingOverrides;
use App\Domain\Pricing\ReservationChargeDelta;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\DetailsEditor;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Text;
use Carbon\CarbonImmutable;

final readonly class SeasonService
{
    public function __construct(private AuditService $audit, private ChargeCalculator $calculator, private BalanceService $balances, private DetailsEditor $details) {}

    /** The first season becomes the current one. */
    public function create(
        ActorContext $actor,
        string $name,
        int $year,
        ?CarbonImmutable $startsOn = null,
        ?CarbonImmutable $endsOn = null,
    ): Season {
        $actor->assertActive();
        $name = Text::required($name, 'name', 100);

        return Transactions::run(function () use ($actor, $name, $year, $startsOn, $endsOn): Season {
            $season = Season::create([
                'name' => $name,
                'year' => $year,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'is_current' => $this->current() === null,
            ]);
            $this->audit->record($actor, 'season.created', 'season', $season->id, after: [
                'name' => $name, 'year' => $year, 'is_current' => $season->is_current,
            ]);

            return $season->refresh();
        });
    }

    /** The year stays: references and reports of the season are known by it. */
    public function updateDetails(
        ActorContext $actor,
        Season $season,
        string $name,
        ?CarbonImmutable $startsOn,
        ?CarbonImmutable $endsOn,
        int $expectedVersion,
    ): Season {
        $actor->assertActive();
        $values = ['name' => Text::required($name, 'name', 100), 'starts_on' => $startsOn, 'ends_on' => $endsOn];

        return Transactions::run(fn (): Season => $this->details->save($actor, 'season', SeasonGuard::lockOpenForUpdate($season->id), $values, $expectedVersion));
    }

    public function current(): ?Season
    {
        return Season::query()->where('is_current', true)->first();
    }

    public function setCurrent(ActorContext $actor, Season $season): Season
    {
        $actor->assertActive();

        return Transactions::run(function () use ($actor, $season): Season {
            // All of them, in one order: two people switching at once can't deadlock.
            Season::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $target = SeasonGuard::lockOpenForUpdate($season->id);
            $previous = $this->current();

            if ($previous?->id === $target->id) {
                return $target;
            }

            $previous?->update(['is_current' => false]); // first: only one row may be current at any moment
            $target->update(['is_current' => true]);
            $this->audit->record($actor, 'season.current_set', 'season', $target->id,
                ['current_season_id' => $previous?->id], ['current_season_id' => $target->id]);

            return $target->refresh();
        });
    }

    public function setSellingPrice(ActorContext $actor, Season $season, ?Money $pricePerKg, ?string $reason, int $expectedVersion): Season
    {
        return $this->setPrice($actor, $season, SeasonPriceField::SellingPrice, $pricePerKg, $reason, $expectedVersion);
    }

    public function setSlaughterFee(ActorContext $actor, Season $season, ?Money $feePerCow, ?string $reason, int $expectedVersion): Season
    {
        return $this->setPrice($actor, $season, SeasonPriceField::SlaughterFee, $feePerCow, $reason, $expectedVersion);
    }

    public function previewSellingPriceChange(Season $season, ?Money $pricePerKg): PriceChangeImpact
    {
        return $this->impact($season, SeasonPriceField::SellingPrice, $pricePerKg);
    }

    public function previewSlaughterFeeChange(Season $season, ?Money $feePerCow): PriceChangeImpact
    {
        return $this->impact($season, SeasonPriceField::SlaughterFee, $feePerCow);
    }

    /** What is still open in the season. It informs whoever closes it and never stops them (D-30). */
    public function review(Season $season): SeasonReview
    {
        $reservations = Reservation::query()->where('season_id', $season->id)->with(ChargeCalculator::RESERVATION_RELATIONS)->orderBy('id')->get();
        $orders = FarmOrder::query()->where('season_id', $season->id)->with('registeredCows')->orderBy('id')->get();
        // The totals of one customer or farm, taken over all of them.
        $customers = new CustomerSummary($this->balances->reservations($reservations), Money::sum($this->balances->customerCredits($season->id)));
        $farms = new FarmSummary($this->balances->farmOrders($orders), Money::sum($this->balances->farmsUnallocated($season->id)));
        $owing = array_filter($customers->reservations, fn (ReservationBalance $b) => $b->remaining()?->isZero() === false);

        return new SeasonReview(
            reservationsNotFinal: $customers->notFinalCount(),
            customersOwing: count(array_unique(array_map(fn (ReservationBalance $b) => $b->reservation->customer_id, $owing))),
            customerRemaining: $customers->remaining(),
            customerOverpaid: $customers->overpaid(),
            customerCredit: $customers->unallocatedCredit->plus($customers->creditOnCancelled()),
            ordersNotFinal: $farms->notFinalCount(),
            farmRemaining: $farms->remaining(),
            farmOverpaid: $farms->overpaid(),
            farmUnallocated: $farms->unallocated,
            sellingPriceMissing: $season->selling_price_per_kg === null,
            slaughterFeeMissing: $season->slaughter_fee_per_cow === null,
            farmPricesMissing: FarmSeasonPrice::query()->where('season_id', $season->id)->whereNull('purchase_price_per_kg')
                ->whereIn('farm_id', $orders->filter(fn (FarmOrder $o) => $o->agreed_count > 0)->pluck('farm_id'))->count(),
            unfinishedDrafts: OperationDraft::query()->unfinished()->inSeason($season->id)->count(),
        );
    }

    public function close(ActorContext $actor, Season $season, string $reason): Season
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $season, $reason): Season {
            $season = SeasonGuard::lockOpenForUpdate($season->id);
            $season->update([
                'status' => SeasonStatus::Closed,
                'closed_at' => now(),
                'closed_by_user_id' => $actor->user->id,
                'version' => $season->version + 1,
            ]);
            $this->audit->record($actor, 'season.closed', 'season', $season->id, reason: $reason);

            return $season->refresh();
        });
    }

    /** Any active user can reopen a season (D-30). */
    public function reopen(ActorContext $actor, Season $season, string $reason): Season
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $season, $reason): Season {
            $season = Season::query()->lockForUpdate()->findOrFail($season->id);

            if ($season->isOpen()) {
                return $season;
            }

            $season->update([
                'status' => SeasonStatus::Open,
                'closed_at' => null,
                'closed_by_user_id' => null,
                'version' => $season->version + 1,
            ]);
            $this->audit->record($actor, 'season.reopened', 'season', $season->id, reason: $reason);

            return $season->refresh();
        });
    }

    /** A first value needs no reason; correcting or clearing one does (A-13, D-18). A stored 0 is a value. */
    private function setPrice(
        ActorContext $actor,
        Season $season,
        SeasonPriceField $field,
        ?Money $new,
        ?string $reason,
        int $expectedVersion,
    ): Season {
        $actor->assertActive();
        $reason = Reason::optional($reason);

        return Transactions::run(function () use ($actor, $season, $field, $new, $reason, $expectedVersion): Season {
            $season = SeasonGuard::lockOpenForUpdate($season->id);

            if ($season->version !== $expectedVersion) {
                throw new StaleVersion;
            }

            if ($new !== null && ! $field->accepts($new)) {
                throw InvalidValue::money($new->format());
            }

            $old = $season->price($field);

            if ($old?->piasters === $new?->piasters) {
                return $season;
            }

            if ($old !== null) {
                $reason = Reason::required($reason);
            }

            $impact = $this->impact($season, $field, $new);
            $season->update([
                $field->value => $new,
                $field->setPrefix().'_at' => $new === null ? null : now(),
                $field->setPrefix().'_by_user_id' => $new === null ? null : $actor->user->id,
                'version' => $season->version + 1,
            ]);
            $season->priceChanges()->create([
                'field' => $field,
                'old_value' => $old,
                'new_value' => $new,
                'reason' => $reason,
                'impact' => $impact->toArray(),
                'changed_by_user_id' => $actor->user->id,
                'changed_at' => now(),
            ]);
            $this->audit->record($actor, 'season.'.$field->setPrefix(), 'season', $season->id,
                [$field->value => $old?->piasters], [$field->value => $new?->piasters], $reason);

            return $season->refresh();
        });
    }

    private function impact(Season $season, SeasonPriceField $field, ?Money $new): PriceChangeImpact
    {
        $overrides = PricingOverrides::forSeasonPrice($field, $new);
        $reservations = Reservation::query()
            ->where(['season_id' => $season->id, 'status' => ReservationStatus::Active])
            ->with(ChargeCalculator::RESERVATION_RELATIONS)
            ->orderBy('id')
            ->get();

        $paid = $this->balances->netPaidByReservation(array_values($reservations->map(fn (Reservation $r) => $r->id)->all()));

        return new PriceChangeImpact(array_values($reservations->map(fn (Reservation $r) => new ReservationChargeDelta(
            $r->id,
            $this->calculator->reservationCharge($r),
            $this->calculator->reservationCharge($r, $overrides),
            $paid[$r->id],
        ))->all()));
    }
}
