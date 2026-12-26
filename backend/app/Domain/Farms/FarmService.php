<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Audit\AuditService;
use App\Domain\Farms\Exceptions\AgreedCountReached;
use App\Domain\Farms\Exceptions\CountBelowRegistered;
use App\Domain\Farms\Exceptions\CowHasActiveAssignment;
use App\Domain\Farms\Exceptions\CowRemoved;
use App\Domain\Farms\Exceptions\InstallmentHasPayments;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Groups\GroupCowAssignment;
use App\Domain\Groups\GroupMember;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Pricing\PricingOverrides;
use App\Domain\Pricing\ReservationChargeDelta;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonGuard;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\DetailsEditor;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Text;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final readonly class FarmService
{
    public const int MAX_NAME = 150;

    public const int MAX_TAG = 50;

    public const int MAX_OWNER_PHONE = 30;

    public const int MAX_LOCATION = 255;

    /** Only catches typing mistakes. */
    public const int MAX_AGREED_COUNT = 10_000;

    public function __construct(private AuditService $audit, private ChargeCalculator $calculator, private BalanceService $balances, private DetailsEditor $details) {}

    public function createOwner(ActorContext $actor, string $name, ?string $phone = null, ?string $notes = null): FarmOwner
    {
        $actor->assertActive();
        $values = self::ownerValues($name, $phone, $notes);

        return Transactions::run(function () use ($actor, $values): FarmOwner {
            $owner = FarmOwner::create($values);
            $this->audit->record($actor, 'farm_owner.created', 'farm_owner', $owner->id, after: $values);

            return $owner->refresh();
        });
    }

    public function createFarm(ActorContext $actor, FarmOwner $owner, string $name, ?string $location = null, ?string $notes = null): Farm
    {
        $actor->assertActive();
        $values = ['farm_owner_id' => $owner->id, ...self::farmValues($name, $location, $notes)];

        return Transactions::run(function () use ($actor, $values): Farm {
            $farm = Farm::create($values);
            $this->audit->record($actor, 'farm.created', 'farm', $farm->id, after: $values);

            return $farm->refresh();
        });
    }

    /** One price covers every order and cow of the farm in this season, also the ones that already exist (D-17). */
    public function setSeasonPurchasePrice(
        ActorContext $actor,
        Season $season,
        Farm $farm,
        ?Money $pricePerKg,
        ?string $reason,
        int $expectedVersion,
    ): FarmSeasonPrice {
        $actor->assertActive();
        $reason = Reason::optional($reason);

        return Transactions::run(function () use ($actor, $season, $farm, $pricePerKg, $reason, $expectedVersion): FarmSeasonPrice {
            SeasonGuard::lockOpen($season->id);
            $this->ensurePriceRow($season->id, $farm->id);
            $price = FarmSeasonPrice::query()->where(['season_id' => $season->id, 'farm_id' => $farm->id])->lockForUpdate()->sole();
            $this->assertVersion($price->version, $expectedVersion);

            if ($pricePerKg !== null && ($pricePerKg->isZero() || $pricePerKg->isNegative())) {
                throw InvalidValue::money($pricePerKg->format());
            }

            $old = $price->purchase_price_per_kg;

            if ($old?->piasters === $pricePerKg?->piasters) {
                return $price;
            }

            if ($old !== null) {
                $reason = Reason::required($reason);
            }

            $impact = $this->previewSeasonPurchasePriceChange($season, $farm, $pricePerKg);
            $price->update([
                'purchase_price_per_kg' => $pricePerKg,
                'price_set_at' => $pricePerKg === null ? null : now(),
                'price_set_by_user_id' => $pricePerKg === null ? null : $actor->user->id,
                'version' => $price->version + 1,
            ]);
            $price->changes()->create([
                'old_price_per_kg' => $old,
                'new_price_per_kg' => $pricePerKg,
                'reason' => $reason,
                'impact' => $impact->toArray(),
                'changed_by_user_id' => $actor->user->id,
                'changed_at' => now(),
            ]);
            $this->audit->record($actor, 'farm.season_price_set', 'farm_season_price', $price->id,
                ['purchase_price_per_kg' => $old?->piasters], ['purchase_price_per_kg' => $pricePerKg?->piasters], $reason);

            return $price->refresh();
        });
    }

    public function previewSeasonPurchasePriceChange(Season $season, Farm $farm, ?Money $pricePerKg): FarmPriceChangeImpact
    {
        $overrides = PricingOverrides::forFarmSeasonPrice($season->id, $farm->id, $pricePerKg);
        $orders = FarmOrder::query()
            ->where(['season_id' => $season->id, 'farm_id' => $farm->id])
            ->where('agreed_count', '>', 0)
            ->with('registeredCows')
            ->orderBy('id')
            ->get();

        return new FarmPriceChangeImpact($this->orderDeltas($orders, $overrides));
    }

    /** An owner and a farm belong to no season, so they can be edited at any time. */
    public function updateOwner(ActorContext $actor, FarmOwner $owner, string $name, ?string $phone, ?string $notes): FarmOwner
    {
        $actor->assertActive();
        $values = self::ownerValues($name, $phone, $notes);

        return Transactions::run(fn (): FarmOwner => $this->details->save($actor, 'farm_owner', FarmOwner::query()->lockForUpdate()->findOrFail($owner->id), $values));
    }

    public function updateFarm(ActorContext $actor, Farm $farm, string $name, ?string $location, ?string $notes): Farm
    {
        $actor->assertActive();
        $values = self::farmValues($name, $location, $notes);

        return Transactions::run(fn (): Farm => $this->details->save($actor, 'farm', Farm::query()->lockForUpdate()->findOrFail($farm->id), $values));
    }

    /** Needs only a number of cows: the price and the cows themselves can come later (FR-04). */
    public function createOrder(ActorContext $actor, Season $season, Farm $farm, int $agreedCount, ?string $notes = null): FarmOrder
    {
        $actor->assertActive();
        $this->assertCount($agreedCount);
        $notes = Text::optional($notes, 'notes', Text::MAX_NOTES);

        return Transactions::run(function () use ($actor, $season, $farm, $agreedCount, $notes): FarmOrder {
            SeasonGuard::lockOpen($season->id);
            $this->ensurePriceRow($season->id, $farm->id);
            $values = ['season_id' => $season->id, 'farm_id' => $farm->id, 'agreed_count' => $agreedCount, 'notes' => $notes];
            $order = FarmOrder::create($values);
            $this->audit->record($actor, 'farm_order.created', 'farm_order', $order->id, after: $values);

            return $order->refresh();
        });
    }

    /** An order that is called off is amended to 0 after its cows are removed (D-28). */
    public function amendCount(ActorContext $actor, FarmOrder $order, int $newCount, string $reason): FarmOrder
    {
        $actor->assertActive();
        $this->assertCount($newCount);
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $order, $newCount, $reason): FarmOrder {
            $order = $this->lockOrder($order);
            $oldCount = $order->agreed_count;

            if ($newCount < $order->registeredCows()->count()) {
                throw new CountBelowRegistered;
            }

            if ($newCount === $oldCount) {
                return $order;
            }

            $order->update(['agreed_count' => $newCount, 'version' => $order->version + 1]);
            $order->amendments()->create([
                'old_count' => $oldCount,
                'new_count' => $newCount,
                'reason' => $reason,
                'amended_by_user_id' => $actor->user->id,
                'amended_at' => now(),
            ]);
            $this->audit->record($actor, 'farm_order.count_amended', 'farm_order', $order->id,
                ['agreed_count' => $oldCount], ['agreed_count' => $newCount], $reason);

            return $order->refresh();
        });
    }

    public function addInstallment(
        ActorContext $actor,
        FarmOrder $order,
        ?CarbonImmutable $dueOn = null,
        ?Money $plannedAmount = null,
        ?string $notes = null,
    ): FarmInstallment {
        $actor->assertActive();
        $values = self::installmentValues($dueOn, $plannedAmount, $notes);

        return Transactions::run(function () use ($actor, $order, $values): FarmInstallment {
            $order = $this->lockOrder($order);
            $installment = $order->installments()->create([
                'season_id' => $order->season_id,
                'seq' => (int) $order->installments()->max('seq') + 1,
                ...$values,
            ]);
            $this->audit->record($actor, 'farm_installment.created', 'farm_installment', $installment->id, after: self::installmentFacts($installment));

            return $installment->refresh();
        });
    }

    public function updateOrderNotes(ActorContext $actor, FarmOrder $order, ?string $notes, int $expectedVersion): FarmOrder
    {
        $actor->assertActive();
        $values = ['notes' => Text::optional($notes, 'notes', Text::MAX_NOTES)];

        return Transactions::run(fn (): FarmOrder => $this->details->save($actor, 'farm_order', $this->lockOrder($order), $values, $expectedVersion));
    }

    public function updateInstallment(
        ActorContext $actor,
        FarmInstallment $installment,
        ?CarbonImmutable $dueOn,
        ?Money $plannedAmount,
        ?string $notes,
    ): FarmInstallment {
        $actor->assertActive();
        $values = self::installmentValues($dueOn, $plannedAmount, $notes);

        return Transactions::run(fn (): FarmInstallment => $this->details->save($actor, 'farm_installment', $this->lockInstallment($installment), $values));
    }

    /** Only a plan can be removed. Once money was put on it, it is part of the history. */
    public function removeInstallment(ActorContext $actor, FarmInstallment $installment): void
    {
        $actor->assertActive();

        Transactions::run(function () use ($actor, $installment): void {
            $installment = $this->lockInstallment($installment);
            if (PaymentAllocation::query()->where('farm_installment_id', $installment->id)->exists()) {
                throw new InstallmentHasPayments;
            }
            $facts = [...self::installmentFacts($installment), 'notes' => $installment->notes];
            $installment->delete();
            $this->audit->record($actor, 'farm_installment.removed', 'farm_installment', $installment->id, before: $facts);
        });
    }

    public function registerCow(ActorContext $actor, FarmOrder $order, ?string $tag = null, ?WeightKg $weight = null): Cow
    {
        $actor->assertActive();
        $tag = $this->cleanTag($tag);

        return Transactions::run(function () use ($actor, $order, $tag, $weight): Cow {
            $order = $this->lockOrder($order);

            if ($this->counts($order)->remaining < 1) {
                throw new AgreedCountReached;
            }

            $cow = $order->cows()->create([
                'season_id' => $order->season_id,
                'farm_id' => $order->farm_id,
                'tag' => $tag,
                'weight_kg' => $weight,
                'weighed_at' => $weight === null ? null : now(),
            ]);
            $this->audit->record($actor, 'cow.registered', 'cow', $cow->id, after: [
                'farm_order_id' => $order->id, 'tag' => $tag, 'weight_kg' => $weight?->toDecimalString(),
            ]);

            return $cow->refresh();
        });
    }

    /** A first tag needs no reason; changing or clearing one does (A-15). */
    public function setCowTag(ActorContext $actor, Cow $cow, ?string $tag, ?string $reason, int $expectedVersion): Cow
    {
        $actor->assertActive();
        $tag = $this->cleanTag($tag);
        $reason = Reason::optional($reason);

        return Transactions::run(function () use ($actor, $cow, $tag, $reason, $expectedVersion): Cow {
            $cow = $this->lockCow($cow, $expectedVersion);
            $old = $cow->tag;

            if ($old === $tag) {
                return $cow;
            }

            if ($old !== null) {
                $reason = Reason::required($reason);
            }

            $cow->update(['tag' => $tag, 'version' => $cow->version + 1]);
            $this->audit->record($actor, 'cow.tag_set', 'cow', $cow->id, ['tag' => $old], ['tag' => $tag], $reason);

            return $cow->refresh();
        });
    }

    /** Null clears the weight. A first weight needs no reason; correcting or clearing one does (A-13). */
    public function recordWeight(ActorContext $actor, Cow $cow, ?WeightKg $weight, ?string $reason, int $expectedVersion): Cow
    {
        $actor->assertActive();
        $reason = Reason::optional($reason);

        return Transactions::run(function () use ($actor, $cow, $weight, $reason, $expectedVersion): Cow {
            $cow = $this->lockCow($cow, $expectedVersion);
            $old = $cow->weight_kg;

            if ($old?->centiKg === $weight?->centiKg) {
                return $cow;
            }

            if ($old !== null) {
                $reason = Reason::required($reason);
            }

            $impact = $this->previewWeightChange($cow, $weight);
            $cow->update([
                'weight_kg' => $weight,
                'weighed_at' => $weight === null ? null : now(),
                'version' => $cow->version + 1,
            ]);
            $this->audit->record($actor, 'cow.weight_recorded', 'cow', $cow->id,
                ['weight_kg' => $old?->toDecimalString()],
                ['weight_kg' => $weight?->toDecimalString(), 'impact' => $impact->toArray()], $reason);

            return $cow->refresh();
        });
    }

    public function previewWeightChange(Cow $cow, ?WeightKg $weight): WeightChangeImpact
    {
        $overrides = PricingOverrides::forCowWeight($cow->id, $weight);
        $reservations = Reservation::query()
            ->whereIn('id', GroupMember::query()->select('reservation_id')->whereNull('ended_at')
                ->whereIn('group_id', GroupCowAssignment::query()->select('group_id')->whereNull('ended_at')->where('cow_id', $cow->id)))
            ->with(ChargeCalculator::RESERVATION_RELATIONS)
            ->orderBy('id')
            ->get();

        $paid = $this->balances->netPaidByReservation(array_values($reservations->map(fn (Reservation $r) => $r->id)->all()));

        return new WeightChangeImpact(
            array_values($reservations->map(fn (Reservation $r) => new ReservationChargeDelta(
                $r->id,
                $this->calculator->reservationCharge($r),
                $this->calculator->reservationCharge($r, $overrides),
                $paid[$r->id],
            ))->all()),
            $this->calculator->cowPurchaseValue($cow),
            $this->calculator->cowPurchaseValue($cow, $overrides),
            $cow->isRemoved() ? null : $this->orderDeltas(collect([$cow->order]), $overrides)[0],
        );
    }

    /** For a cow that must not be paid for. Its place and tag become free, and it can't be restored (D-24, A-16). */
    public function removeCow(ActorContext $actor, Cow $cow, string $reason): Cow
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $cow, $reason): Cow {
            $this->lockOrder($cow->order);
            $cow = $this->lockCow($cow);

            if ($cow->activeAssignment()->exists()) {
                throw new CowHasActiveAssignment;
            }

            $cow->update([
                'removed_at' => now(),
                'removed_by_user_id' => $actor->user->id,
                'removed_reason' => $reason,
                'version' => $cow->version + 1,
            ]);
            $this->audit->record($actor, 'cow.removed', 'cow', $cow->id, reason: $reason);

            return $cow->refresh();
        });
    }

    public function counts(FarmOrder $order): FarmOrderCounts
    {
        $registered = $order->registeredCows()->count();

        return new FarmOrderCounts($order->agreed_count, $registered, $order->agreed_count - $registered);
    }

    /**
     * @param  Collection<int, FarmOrder>  $orders
     * @return list<FarmOrderPayableDelta>
     */
    private function orderDeltas(Collection $orders, PricingOverrides $overrides): array
    {
        $paid = $this->balances->paidByFarmOrder(array_values($orders->map(fn (FarmOrder $order) => $order->id)->all()));

        return array_values($orders->map(fn (FarmOrder $order) => new FarmOrderPayableDelta(
            $order->id,
            $this->calculator->farmOrderPayable($order),
            $this->calculator->farmOrderPayable($order, $overrides),
            $this->calculator->farmOrderWeighedValue($order),
            $this->calculator->farmOrderWeighedValue($order, $overrides),
            $paid[$order->id],
        ))->all());
    }

    /** Created before it is referenced or locked, so two people can't create it twice. */
    private function ensurePriceRow(int $seasonId, int $farmId): void
    {
        FarmSeasonPrice::query()->insertOrIgnore([
            'season_id' => $seasonId, 'farm_id' => $farmId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lockOrder(FarmOrder $order): FarmOrder
    {
        SeasonGuard::lockOpen($order->season_id);

        return FarmOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    /** Money is put on an installment under the lock of its order, so this lock keeps it away. */
    private function lockInstallment(FarmInstallment $installment): FarmInstallment
    {
        $this->lockOrder($installment->order);

        return FarmInstallment::query()->lockForUpdate()->findOrFail($installment->id);
    }

    /** @return array{name: string, phone: ?string, notes: ?string} */
    private static function ownerValues(string $name, ?string $phone, ?string $notes): array
    {
        return [
            'name' => Text::required($name, 'name', self::MAX_NAME),
            'phone' => Text::optional($phone, 'phone', self::MAX_OWNER_PHONE),
            'notes' => Text::optional($notes, 'notes', Text::MAX_NOTES),
        ];
    }

    /** @return array{name: string, location: ?string, notes: ?string} */
    private static function farmValues(string $name, ?string $location, ?string $notes): array
    {
        return [
            'name' => Text::required($name, 'name', self::MAX_NAME),
            'location' => Text::optional($location, 'location', self::MAX_LOCATION),
            'notes' => Text::optional($notes, 'notes', Text::MAX_NOTES),
        ];
    }

    /** @return array{due_on: ?CarbonImmutable, planned_amount: ?Money, notes: ?string} */
    private static function installmentValues(?CarbonImmutable $dueOn, ?Money $plannedAmount, ?string $notes): array
    {
        if ($plannedAmount !== null && ($plannedAmount->isZero() || $plannedAmount->isNegative())) {
            throw InvalidValue::money($plannedAmount->format());
        }

        return ['due_on' => $dueOn, 'planned_amount' => $plannedAmount, 'notes' => Text::optional($notes, 'notes', Text::MAX_NOTES)];
    }

    /** @return array<string, int|string|null> */
    private static function installmentFacts(FarmInstallment $installment): array
    {
        return [
            'farm_order_id' => $installment->farm_order_id,
            'seq' => $installment->seq,
            'due_on' => $installment->due_on?->toDateString(),
            'planned_amount' => $installment->planned_amount?->piasters,
        ];
    }

    private function lockCow(Cow $cow, ?int $expectedVersion = null): Cow
    {
        SeasonGuard::lockOpen($cow->season_id);
        $cow = Cow::query()->lockForUpdate()->findOrFail($cow->id);

        if ($cow->isRemoved()) {
            throw new CowRemoved;
        }

        $this->assertVersion($cow->version, $expectedVersion ?? $cow->version);

        return $cow;
    }

    private function assertVersion(int $actual, int $expected): void
    {
        if ($actual !== $expected) {
            throw new StaleVersion;
        }
    }

    private function assertCount(int $count): void
    {
        if ($count < 0 || $count > self::MAX_AGREED_COUNT) {
            throw InvalidValue::count($count, self::MAX_AGREED_COUNT);
        }
    }

    private function cleanTag(?string $tag): ?string
    {
        return Text::optional(Digits::fromInput($tag ?? ''), 'tag', self::MAX_TAG);
    }
}
