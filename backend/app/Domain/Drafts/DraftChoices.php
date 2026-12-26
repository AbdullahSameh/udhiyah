<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmOwner;
use App\Domain\Finance\AllocationStatus;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupMember;
use App\Domain\Groups\GroupStatus;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** What a field can be answered with. An answer that isn't in here is refused, whoever sends it. */
final class DraftChoices
{
    private const array ALLOCATABLE = [TransactionType::CustomerPayment, TransactionType::FarmPayment];

    /**
     * Records as a query. Fixed values, and the orders of a farm with their installments, as a list.
     *
     * @return Builder<covariant Model>|list<PaymentMethod|OutflowCategory|FarmOrder|FarmInstallment>
     */
    public function for(DraftField $field, Answers $answers, ?string $search = null): Builder|array
    {
        $season = $answers->seasonId;

        return match ($field->kind) {
            FieldKind::Customer => Customer::query()->when($search !== null, fn ($q) => $q->matching((string) $search))->with('primaryPhone')->orderBy('name')->orderBy('id'),
            FieldKind::OwnPhone => CustomerPhone::query()->where('customer_id', $field->option('customer'))
                ->when($field->option('secondary'), fn ($q) => $q->where('is_primary', false))->orderByDesc('is_primary')->orderBy('id'),
            FieldKind::Season => Season::query()->where('status', SeasonStatus::Open)->orderByDesc('year'),
            FieldKind::Reservation => $this->reservations($field, $season, $search),
            FieldKind::Group => CowGroup::query()->where('season_id', $season)
                ->where('status', $field->option('closed') ? GroupStatus::Closed : GroupStatus::Open)
                ->whereKeyNot($field->option('except') ?? 0)->orderBy('id'),
            FieldKind::Member => GroupMember::query()->where('group_id', $field->option('group'))->whereNull('ended_at')->with('reservation.customer')->orderBy('id'),
            FieldKind::Farm => Farm::query()->orderBy('name')->orderBy('id'),
            FieldKind::FarmOwner => FarmOwner::query()->orderBy('name')->orderBy('id'),
            FieldKind::FarmOrder => $this->orders($field, $season)->with('farm'),
            FieldKind::Installment => FarmInstallment::query()->where('season_id', $season)->with('order')->orderBy('farm_order_id')->orderBy('seq'),
            FieldKind::Cow => Cow::query()->where('season_id', $season)->whereNull('removed_at')
                ->when($field->option('free'), fn ($q) => $q->whereDoesntHave('activeAssignment'))->with('farm')->orderBy('id'),
            FieldKind::Account => FinancialAccount::query()->where('is_active', true)->whereKeyNot($field->option('except') ?? 0)->orderBy('name'),
            FieldKind::Transaction => FinancialTransaction::query()->where('season_id', $season)
                ->when($field->option('reversible'), fn ($q) => $q->where('type', '<>', TransactionType::Reversal)->whereDoesntHave('reversedBy'))
                ->when($field->option('allocatable'), fn ($q) => $q->whereIn('type', self::ALLOCATABLE)->whereDoesntHave('reversedBy'))->orderByDesc('id'),
            FieldKind::Allocation => PaymentAllocation::query()->where(['season_id' => $season, 'status' => AllocationStatus::Active])
                ->whereHas('transaction', fn ($q) => $q->whereIn('type', self::ALLOCATABLE)->whereDoesntHave('reversedBy'))->orderBy('id'),
            FieldKind::Method => PaymentMethod::cases(),
            FieldKind::Category => OutflowCategory::cases(),
            FieldKind::Target, FieldKind::Lines => $field->option('farm') === null
                ? $this->reservations($field, $season, $search)
                : $this->farmTargets($field, $season),
            default => throw new LogicException("{$field->name} has no choices."),
        };
    }

    public function has(DraftField $field, int $id, Answers $answers): bool
    {
        $choices = $this->for($field, $answers);

        return $choices instanceof Builder && $choices->whereKey($id)->exists();
    }

    /** @param array<string, mixed> $target {reservation}, {order} or {installment}: id */
    public function hasTarget(DraftField $field, array $target, Answers $answers): bool
    {
        if ($field->option('either') === true) {
            return (is_int($target['reservation'] ?? null) && Reservation::query()->where('season_id', $answers->seasonId)->whereKey($target['reservation'])->exists())
                || (is_int($target['order'] ?? null) && $this->orders($field, $answers->seasonId)->whereKey($target['order'])->exists());
        }
        if ($field->option('farm') === null) {
            return is_int($target['reservation'] ?? null) && $this->has($field, $target['reservation'], $answers);
        }
        foreach ($this->farmTargets($field, $answers->seasonId) as $choice) {
            if (array_intersect_key($target, ['order' => 1, 'installment' => 1]) === Answers::ofTarget($choice)) {
                return true;
            }
        }

        return false;
    }

    /** @return Builder<Reservation> */
    private function reservations(DraftField $field, ?int $season, ?string $search): Builder
    {
        $status = $field->option('status') ?? ReservationStatus::Active;

        return Reservation::query()->where('season_id', $season)->with('customer')
            ->when($status !== 'any', fn ($q) => $q->where(fn ($either) => $either->where('status', $status)->orWhereIn('id', $field->option('also') ?? [])))
            ->when($field->option('customer') !== null, fn ($q) => $q->where('customer_id', $field->option('customer')))
            ->when($field->option('ungrouped'), fn ($q) => $q->whereDoesntHave('activeMembership'))
            ->when($search !== null, function ($q) use ($search) {
                $byReference = Reservation::findByReference((string) $search);
                $byReference === null
                    ? $q->whereIn('customer_id', Customer::query()->matching((string) $search)->select('id'))
                    : $q->whereKey($byReference->id);
            })
            ->whereKeyNot($field->option('except') ?? 0)
            ->when($field->option('first') !== null, fn ($q) => $q->orderByRaw('customer_id <> ?', [$field->option('first')]))
            ->orderBy('id');
    }

    /** @return Builder<FarmOrder> */
    private function orders(DraftField $field, ?int $season): Builder
    {
        return FarmOrder::query()->where('season_id', $season)
            ->when($field->option('farm') !== null, fn ($q) => $q->where('farm_id', $field->option('farm')))
            ->whereKeyNot($field->option('except') ?? 0)->orderBy('id');
    }

    /** @return list<FarmOrder|FarmInstallment> */
    private function farmTargets(DraftField $field, ?int $season): array
    {
        $orders = $this->orders($field, $season)->with(['farm', 'installments' => fn ($q) => $q->orderBy('seq')])->get();

        return array_values($orders->flatMap(fn (FarmOrder $order): array => $field->option('orders_only')
            ? [$order]
            : [$order, ...$order->installments->each(fn (FarmInstallment $i) => $i->setRelation('order', $order))])->all());
    }
}
