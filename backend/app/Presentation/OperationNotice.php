<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmOwner;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Finance\AccountKind;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\DuplicateDetector;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\ReceiptService;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Channel;
use App\Domain\Team\TeamGroup;
use App\Models\User;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnhandledMatchError;

/**
 * Tells the team about one saved operation, from what the log says and the records it points to. Never a phone number,
 * notes, a password or for whom a reservation is (D-42).
 */
final readonly class OperationNotice
{
    /** What an operation is told as, when it did several things. Otherwise its first loud entry, or its first one. */
    private const array MAIN = [
        'transaction.corrected', 'transaction.reversed',
        'payment.posted', 'refund.posted', 'farm_payment.posted', 'other_outflow.posted', 'transfer.posted', 'allocation.moved',
        'reservation.created', 'reservation.cancelled', 'reservation.share_changed', 'farm.created',
    ];

    private const int MAX_EXTRA = 8;

    /** @var array<string, class-string<Model>> */
    private const array RECORDS = [
        'financial_transaction' => FinancialTransaction::class, 'reservation' => Reservation::class, 'customer' => Customer::class,
        'group' => CowGroup::class, 'cow' => Cow::class, 'farm' => Farm::class, 'farm_owner' => FarmOwner::class, 'farm_order' => FarmOrder::class,
        'farm_installment' => FarmInstallment::class, 'farm_season_price' => FarmSeasonPrice::class, 'season' => Season::class,
        'financial_account' => FinancialAccount::class, 'user' => User::class, 'team_group' => TeamGroup::class,
    ];

    public function __construct(
        private BalanceService $balances,
        private DuplicateDetector $duplicates,
        private ReceiptService $receipts,
    ) {}

    /** Null when there is nothing to tell. */
    public function for(int $operationId): ?Notice
    {
        $entries = self::entries($operationId);
        $level = self::level($entries);
        if ($level === NoticeLevel::None) {
            return null;
        }
        $main = self::main($entries);
        $record = self::record($main);
        $original = match (true) {
            ! $record instanceof FinancialTransaction => null,
            $main->action === 'transaction.corrected' => $record,
            $main->action === 'transaction.reversed' => $record->reverses,
            default => null,
        };
        $about = $main->action === 'transaction.corrected' ? $original?->correctedBy : ($record instanceof FinancialTransaction ? $record : null);

        $subject = $about ?? $record;
        $text = [
            self::headline($main, $subject),
            ...match (true) {
                $main->action === 'transaction.corrected' && $original !== null && $about !== null => $this->correction($original, $about),
                $original !== null => $this->reversal($original),
                $record instanceof FinancialTransaction && str_ends_with($main->action, '.posted') => $this->transaction($record),
                default => $this->change($main, $record),
            },
            ...$this->others($entries, $main),
            $main->reason === null || $main->action === 'other_outflow.posted' ? null : __('Reason').': '.$main->reason,
            ...($about === null || $original !== null && $main->action === 'transaction.reversed' ? [] : $this->warnings($about)),
            '',
            self::signature($main),
        ];

        return new Notice(
            implode("\n", array_filter($text, fn (?string $line) => $line !== null)),
            $level === NoticeLevel::Loud,
            $subject === null ? null : self::reference($subject),
            match (true) {
                $subject instanceof Customer => $subject,
                $subject instanceof FinancialTransaction, $subject instanceof Reservation => $subject->customer,
                default => null,
            },
            $about,
            $original,
        );
    }

    /** When the full text can't be made: what happened, who did it and when. */
    public static function short(int $operationId): ?Notice
    {
        $entries = self::entries($operationId);
        try {
            $main = self::main($entries);
            if (self::level($entries) === NoticeLevel::None) {
                return null;
            }
            $headline = self::headline($main, null);
        } catch (UnhandledMatchError) {
            // An action this version doesn't know. The team still has to hear that something was saved.
            [$main, $headline] = [$entries->firstOrFail(), '✅ '.__('Something was saved')];
        }

        return new Notice(implode("\n", [$headline, __('The details could not be written here. See the control panel.'), '', self::signature($main)]), true);
    }

    public static function title(string $action): string
    {
        return match ($action) {
            'payment.posted' => __('Payment received'),
            'refund.posted' => __('Refund'),
            'farm_payment.posted' => __('Farm payment'),
            'other_outflow.posted' => __('Expense'),
            'transfer.posted' => __('Transfer between accounts'),
            'transaction.corrected' => __('Transaction corrected'),
            'transaction.reversed' => __('Transaction reversed'),
            'allocation.created' => __('Money put on a reservation or order'),
            'allocation.voided' => __('Money taken off a reservation or order'),
            'allocation.moved' => __('Money moved'),
            'reservation.created' => __('New reservation'),
            'reservation.share_changed' => __('Share changed'),
            'reservation.cancelled' => __('Reservation cancelled'),
            'reservation.kept_amount_set' => __('Amount kept from a cancelled reservation'),
            'reservation.details_changed' => __('Reservation details changed'),
            'receipt.attached' => __('Receipt attached'),
            'customer.created' => __('New customer'),
            'customer.renamed' => __('Customer renamed'),
            'customer.phone_added' => __('Number added to a customer'),
            'customer.phone_primary_set' => __('Main number of a customer changed'),
            'customer.phone_released' => __('Number removed from a customer'),
            'customer.details_changed' => __('Customer details changed'),
            'group.created' => __('New group'),
            'group.member_added' => __('Reservation added to a group'),
            'group.member_removed' => __('Reservation removed from a group'),
            'group.member_moved' => __('Reservation moved to another group'),
            'group.cow_assigned' => __('Cow assigned to a group'),
            'group.cow_unassigned' => __('Cow taken from a group'),
            'group.closed' => __('Group closed'),
            'group.reopened' => __('Group reopened'),
            'group.details_changed' => __('Group details changed'),
            'cow.registered' => __('Cow registered'),
            'cow.tag_set' => __('Tag number changed'),
            'cow.weight_recorded' => __('Weight recorded'),
            'cow.removed' => __('Cow removed'),
            'farm.created' => __('New farm'),
            'farm.details_changed' => __('Farm details changed'),
            'farm.season_price_set' => __('Farm price changed'),
            'farm_owner.created' => __('New farm owner'),
            'farm_owner.details_changed' => __('Farm owner details changed'),
            'farm_order.created' => __('New farm order'),
            'farm_order.count_amended' => __('Agreed number of cows changed'),
            'farm_order.details_changed' => __('Farm order details changed'),
            'farm_installment.created' => __('Installment planned'),
            'farm_installment.removed' => __('Installment removed'),
            'farm_installment.details_changed' => __('Installment changed'),
            'season.created' => __('New season'),
            'season.current_set' => __('Current season changed'),
            'season.closed' => __('Season closed'),
            'season.reopened' => __('Season reopened'),
            'season.selling_price_set' => __('Selling price changed'),
            'season.slaughter_fee_set' => __('Slaughtering fee changed'),
            'season.details_changed' => __('Season details changed'),
            'account.created' => __('New account'),
            'account.renamed' => __('Account renamed'),
            'account.opening_balance_set' => __('Opening balance changed'),
            'account.activated' => __('Account in use again'),
            'account.deactivated' => __('Account no longer in use'),
            'user.created' => __('New user'),
            'user.updated' => __('User details changed'),
            'user.password_set' => __('Password of a user changed'),
            'user.activated' => __('User activated'),
            'user.deactivated' => __('User deactivated'),
            'telegram.linked' => __('Telegram account linked'),
            'telegram.unlinked' => __('Telegram account unlinked'),
            'team_group.settings_changed' => __('Settings of this group changed'),
            default => throw new UnhandledMatchError($action),
        };
    }

    /** @return Collection<int, AuditLog> */
    private static function entries(int $operationId): Collection
    {
        return AuditLog::query()->where('operation_id', $operationId)->orderBy('id')->get();
    }

    /** @param Collection<int, AuditLog> $entries */
    private static function level(Collection $entries): NoticeLevel
    {
        return NoticeLevel::from((int) $entries->max(fn (AuditLog $e) => NoticeLevel::of($e->action)->value));
    }

    /** @param Collection<int, AuditLog> $entries */
    private static function main(Collection $entries): AuditLog
    {
        foreach (self::MAIN as $action) {
            $entry = $entries->firstWhere('action', $action);
            if ($entry !== null) {
                return $entry;
            }
        }

        return $entries->sortByDesc(fn (AuditLog $e) => NoticeLevel::of($e->action)->value)->firstOrFail(); // keeps the order of equal ones
    }

    private static function headline(AuditLog $main, ?Model $subject): string
    {
        $mark = in_array($main->action, ['transaction.corrected', 'transaction.reversed', 'reservation.cancelled', 'allocation.voided'], true) ? '↩️' : '✅';

        return "{$mark} ".self::title($main->action).($subject === null ? '' : ' — '.self::name($subject));
    }

    private static function signature(AuditLog $entry): string
    {
        $user = $entry->actor_user_id === null ? null : User::query()->find($entry->actor_user_id)?->name;

        return Show::join($user ?? __('The system'), match (Channel::from($entry->channel)) {
            Channel::Telegram => __('from the bot'),
            Channel::Panel => __('from the control panel'),
            Channel::System => null,
        }, Show::dateTime($entry->created_at));
    }

    /** Null for a record that no longer exists. */
    public static function record(AuditLog $entry): ?Model
    {
        $class = self::RECORDS[$entry->entity_type] ?? null;

        return $class === null || $entry->entity_id === null ? null : $class::query()->find($entry->entity_id);
    }

    public static function name(Model $record): string
    {
        return match (true) {
            $record instanceof FinancialTransaction => $record->reference,
            $record instanceof Reservation => Show::join($record->reference, $record->customer->name, Show::share($record->share())),
            $record instanceof Customer => Show::join($record->name, $record->reference),
            $record instanceof CowGroup => $record->reference,
            $record instanceof Cow => Show::join($record->reference, $record->farm->name),
            $record instanceof FarmOrder => Show::join($record->reference, $record->farm->name),
            $record instanceof FarmInstallment => Show::join(__('Installment :number', ['number' => $record->seq]), $record->order->reference),
            $record instanceof FarmSeasonPrice => Show::join($record->farm->name, $record->season->name),
            default => (string) ($record->getAttribute('name') ?? $record->getAttribute('title')),
        };
    }

    /** Null for a record that has no page in the bot. */
    private static function reference(Model $record): ?string
    {
        return match (true) {
            $record instanceof FinancialTransaction, $record instanceof Reservation, $record instanceof Customer, $record instanceof CowGroup,
            $record instanceof Cow, $record instanceof FarmOrder => $record->reference,
            $record instanceof FarmInstallment => $record->order->reference,
            default => null,
        };
    }

    /** @return list<string> */
    private function transaction(FinancialTransaction $tx): array
    {
        $facts = self::facts($tx);
        $facts[__('Date')] = $tx->occurred_on->equalTo(BusinessDate::of($tx->posted_at)) ? null : $facts[__('Date')];

        return [...self::labelled($facts), ...$this->covers($tx)];
    }

    /** @return list<string> */
    private function correction(FinancialTransaction $old, FinancialTransaction $new): array
    {
        [$before, $after] = [self::facts($old), self::facts($new)];
        $changes = [];
        foreach ($after as $label => $value) {
            if ($value !== $before[$label]) {
                $changes[$label] = Show::change($before[$label] ?? __('Nothing'), $value ?? __('Nothing'));
            }
        }

        return [
            __('Replaces :reference', ['reference' => $old->reference]),
            ...array_filter([$new->customer->name ?? $new->farm?->name]),
            ...($changes === [] ? [__('Only what it pays for or its notes changed.')] : self::labelled($changes)),
            ...$this->covers($new),
        ];
    }

    /** @return list<string> */
    private function reversal(FinancialTransaction $original): array
    {
        $facts = self::facts($original);

        return [
            __('Reverses :reference', ['reference' => $original->reference]).' · '.Show::transactionType($original->type),
            ...self::labelled([__('Amount') => $facts[__('Amount')], __('Customer') => $facts[__('Customer')], __('Farm') => $facts[__('Farm')]]),
            ...array_values(array_map(fn (Reservation|FarmOrder $t) => '• '.Show::join(self::name($t), $this->remaining($t)), self::targets($original))),
        ];
    }

    /** @return array<string, string|null> by label */
    public static function facts(FinancialTransaction $tx): array
    {
        return [
            __('Amount') => Show::money($tx->amount),
            __('Customer') => $tx->customer?->name,
            __('Farm') => $tx->farm?->name,
            __('Kind of expense') => $tx->outflow_category === null ? null : Show::outflowCategory($tx->outflow_category),
            __('Paid to') => $tx->payee_text,
            __('What it was for') => $tx->type === TransactionType::OtherOutflow ? $tx->reason : null,
            __('Payment method') => $tx->method === null ? null : Show::paymentMethod($tx->method),
            __('Account') => $tx->to_account_id === null ? $tx->account->name : Show::change($tx->account->name, (string) $tx->toAccount?->name),
            __('Date') => $tx->occurred_on->toDateString(),
        ];
    }

    /**
     * What it pays for, with what is still to be paid there.
     *
     * @return list<string>
     */
    private function covers(FinancialTransaction $tx): array
    {
        $lines = $tx->activeAllocations()->with(['reservation.customer', 'farmOrder.farm', 'installment.order.farm'])->orderBy('id')->get()
            ->map(fn (PaymentAllocation $a) => '• '.Show::join(self::name($a->target()), Show::money($a->amount), $this->remaining(self::payable($a))))->all();
        $isSplit = in_array($tx->type, [TransactionType::CustomerPayment, TransactionType::FarmPayment], true);

        return array_values([...$lines, ...($isSplit && ! $tx->unallocated()->isZero() ? [__('On no reservation or order').': '.Show::money($tx->unallocated())] : [])]);
    }

    private function remaining(Reservation|FarmOrder $target): string
    {
        if ($target instanceof Reservation) {
            $balance = $this->balances->reservation($target);

            return $target->isActive() && ! $balance->charge->total()->isFinalized() ? __('Total').': '.Show::charge($balance->charge->total()) : Show::reservationSettlement($balance);
        }
        $balance = $this->balances->farmOrder($target);

        return $balance->payable->isFinalized() ? Show::farmOrderSettlement($balance) : __('Total').': '.Show::charge($balance->payable);
    }

    private static function payable(PaymentAllocation $allocation): Reservation|FarmOrder
    {
        $target = $allocation->target();

        return $target instanceof FarmInstallment ? $target->order : $target;
    }

    /** @return array<string, Reservation|FarmOrder> each once */
    private static function targets(FinancialTransaction $tx): array
    {
        return $tx->allocations()->with(['reservation.customer', 'farmOrder.farm', 'installment.order.farm'])->orderBy('id')->get()
            ->mapWithKeys(fn (PaymentAllocation $a) => [self::payable($a)->reference => self::payable($a)])->all();
    }

    /** @return list<string> */
    private function warnings(FinancialTransaction $tx): array
    {
        $similar = $this->duplicates->before($tx)->map(fn (FinancialTransaction $other) => $other->reference)->all();
        $sameReceipt = $this->receipts->alsoOn($tx)->map(fn (FinancialTransaction $other) => $other->reference)->all();

        return array_values(array_filter([
            $similar === [] ? null : '⚠️ '.__('A similar transaction: :references', ['references' => implode(__(', '), $similar)]),
            $sameReceipt === [] ? null : '⚠️ '.__('The same receipt is also on: :references', ['references' => implode(__(', '), $sameReceipt)]),
            $tx->occurred_on->lessThan(BusinessDate::of($tx->posted_at)) ? '⚠️ '.__('With an earlier date: :date', ['date' => $tx->occurred_on->toDateString()]) : null,
        ]));
    }

    /**
     * Everything that isn't a new transaction.
     *
     * @return list<string>
     */
    private function change(AuditLog $entry, ?Model $record): array
    {
        if (str_starts_with($entry->action, 'allocation.')) {
            return $this->allocation($entry, $record);
        }
        $lines = match (true) {
            str_ends_with($entry->action, '.details_changed') => [__('Changed').': '.implode(__(', '), array_unique(array_map(self::label(...), array_keys($entry->after ?? []))))],
            $entry->action === 'user.updated' => [__('Changed').': '.implode(__(', '), array_map(self::label(...), array_keys(array_diff_assoc($entry->after ?? [], $entry->before ?? []))))],
            $entry->action === 'receipt.attached' && $record instanceof FinancialTransaction => [Show::join(Show::transactionType($record->type), Show::money($record->amount), $record->customer->name ?? $record->farm?->name)],
            default => self::values($entry),
        };
        if ($record instanceof Reservation && in_array($entry->action, ['reservation.created', 'reservation.share_changed', 'reservation.cancelled', 'reservation.kept_amount_set'], true)) {
            $lines[] = $this->remaining($record);
        }

        return array_values(array_filter([...$lines, ...self::related($entry)]));
    }

    /** @return list<string> */
    private function allocation(AuditLog $entry, ?Model $record): array
    {
        $after = $entry->after ?? $entry->before ?? [];
        $target = match (true) {
            isset($after['reservation_id']) => Reservation::query()->find($after['reservation_id']),
            isset($after['farm_order_id']) => FarmOrder::query()->find($after['farm_order_id']),
            isset($after['farm_installment_id']) => FarmInstallment::query()->find($after['farm_installment_id'])?->order,
            isset($after['to_reservation_id']) => Reservation::query()->find($after['to_reservation_id']),
            isset($after['to_farm_order_id']) => FarmOrder::query()->find($after['to_farm_order_id']),
            default => null,
        };
        $places = $entry->action === 'allocation.moved' ? [__('From') => $record, __('To') => $target] : [__('Reservation or order') => $target];
        $lines = [__('Amount').': '.Show::money(Money::fromPiasters((int) $after['amount']))];
        foreach ($places as $label => $place) {
            if ($place instanceof Reservation || $place instanceof FarmOrder) {
                $lines[] = "{$label}: ".Show::join(self::name($place), $this->remaining($place));
            }
        }

        return $lines;
    }

    /**
     * What the log holds as values, in words. Anything it holds that isn't listed here is left out.
     *
     * @return list<string>
     */
    private static function values(AuditLog $entry): array
    {
        $lines = [];
        foreach ($entry->after ?? [] as $key => $value) {
            $before = $entry->before ?? [];
            $shown = self::value($key, $value);
            if ($shown === null || (! array_key_exists($key, $before) && $key === 'name') || (array_key_exists($key, $before) && $before[$key] === $value)) {
                continue;
            }
            // Something set for the first time has no old value worth showing.
            $lines[] = self::label($key).': '.(isset($before[$key]) ? Show::change((string) self::value($key, $before[$key]), $shown) : $shown);
        }

        return $lines;
    }

    /** Null for what isn't told in the group. */
    public static function value(string $key, mixed $value): ?string
    {
        $isText = is_string($value) && $value !== '';

        return match ($key) {
            'purchase_price_per_kg', 'selling_price_per_kg', 'kept_amount', 'opening_balance', 'planned_amount', 'amount' => Show::money(is_int($value) ? Money::fromPiasters($value) : null),
            'slaughter_fee_per_cow' => Show::fee(is_int($value) ? Money::fromPiasters($value) : null),
            'weight_kg' => Show::weight($isText ? WeightKg::fromDecimalString($value) : null),
            'share' => $isText ? Show::share(ShareFraction::parse($value)) : null,
            'tag' => $isText ? $value : __('Nothing'),
            'locale' => $isText ? (string) (config()->array('app.locales')[$value] ?? $value) : null,
            'name', 'due_on', 'opening_balance_on', 'summary_at' => $isText ? $value : null,
            'kind' => $isText ? Show::accountKind(AccountKind::from($value)) : null,
            'agreed_count', 'overdue_hours', 'seq' => is_int($value) ? (string) $value : null,
            default => null,
        };
    }

    private static function label(string $key): string
    {
        return self::field($key) ?? __('Notes');
    }

    /** Null for a value it has no name for. */
    public static function field(string $key): ?string
    {
        return match ($key) {
            'purchase_price_per_kg' => __('Farm price per kg'),
            'selling_price_per_kg' => __('Selling price per kg'),
            'slaughter_fee_per_cow' => __('Slaughtering fee per cow'),
            'kept_amount' => __('Kept'),
            'opening_balance' => __('Opening balance'),
            'opening_balance_on' => __('Date'),
            'planned_amount' => __('Planned amount'),
            'due_on' => __('Due on'),
            'weight_kg' => __('Weight'),
            'share' => __('Share'),
            'tag' => __('Tag number'),
            'locale' => __('Language'),
            'name' => __('Name'),
            'email' => __('Email'),
            'phone' => __('Phone'),
            'location' => __('Location'),
            'beneficiary_name' => __('On behalf of'),
            'starts_on' => __('Starts on'),
            'ends_on' => __('Ends on'),
            'agreed_count' => __('Agreed cows'),
            'summary_at' => __('Daily summary at'),
            'overdue_hours' => __('Remind about an unfinished operation after (hours)'),
            'title' => __('Name'),
            'amount' => __('Amount'),
            'is_current' => __('Current season'),
            'phones' => __('Phone'),
            'year' => __('Year'),
            'seq' => __('Installment'),
            'kind' => __('Kind'),
            'notes' => __('Notes'),
            default => null,
        };
    }

    /** Every kind of record an entry can name, with what its name needs, so that a list is loaded at once. */
    private const array NEEDS = [
        'reservation' => ['customer'], 'cow' => ['farm'], 'farm_order' => ['farm'], 'farm_installment' => ['order'], 'farm_season_price' => ['farm', 'season'],
    ];

    /**
     * The records of many entries, by the id of the entry.
     *
     * @param  iterable<AuditLog>  $entries
     * @return array<int, Model>
     */
    public static function records(iterable $entries): array
    {
        $records = [];
        foreach (collect($entries)->whereNotNull('entity_id')->groupBy('entity_type') as $type => $ofType) {
            $class = self::RECORDS[$type] ?? null;
            $found = $class === null ? collect() : $class::query()->with(self::NEEDS[$type] ?? [])->findMany($ofType->pluck('entity_id')->unique())->keyBy(fn (Model $m) => $m->getKey());
            foreach ($ofType as $entry) {
                $record = $found->get($entry->entity_id);
                if ($record !== null) {
                    $records[$entry->id] = $record;
                }
            }
        }

        return $records;
    }

    /**
     * The names of the other records these values point to, by kind; `to_` stands before the kind of what money was moved to.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, string>
     */
    public static function namedRecords(?array $values): array
    {
        $names = [];
        foreach (['reservation', 'cow', 'group', 'farm_order', 'farm_installment', 'customer', 'season', 'farm'] as $type) {
            foreach ([$type, "to_{$type}"] as $kind) {
                $record = isset($values["{$kind}_id"]) ? self::RECORDS[$type]::query()->find($values["{$kind}_id"]) : null;
                if ($record !== null) {
                    $names[$kind] = self::name($record);
                }
            }
        }

        return $names;
    }

    /**
     * The other records an entry names.
     *
     * @return list<string>
     */
    private static function related(AuditLog $entry): array
    {
        $lines = [];
        foreach (['reservation_id' => Reservation::class, 'cow_id' => Cow::class, 'group_id' => CowGroup::class, 'farm_order_id' => FarmOrder::class] as $key => $class) {
            $find = function (?array $values) use ($key, $class): ?string {
                $record = isset($values[$key]) ? $class::query()->find($values[$key]) : null;

                return $record === null ? null : self::name($record);
            };
            [$before, $after] = [$find($entry->before), $find($entry->after)];
            $lines[] = $before !== null && $after !== null ? Show::change($before, $after) : $after ?? $before;
        }

        return array_values(array_filter($lines));
    }

    /**
     * What else the same operation did, one line each.
     *
     * @param  Collection<int, AuditLog>  $entries
     * @return list<string>
     */
    private function others(Collection $entries, AuditLog $main): array
    {
        $isCorrection = $main->action === 'transaction.corrected';
        $lines = [];
        foreach ($entries as $entry) {
            if ($entry->id === $main->id || NoticeLevel::of($entry->action) === NoticeLevel::None || ($isCorrection && in_array($entry->entity_type, ['financial_transaction'], true))) {
                continue;
            }
            $record = self::record($entry);
            $isSame = $entry->entity_type === $main->entity_type && $entry->entity_id === $main->entity_id;
            $about = array_filter([$record === null || $isSame ? null : self::name($record), ...($isSame ? self::related($entry) : [])]);
            $lines[] = '• '.self::title($entry->action).($about === [] ? '' : ': '.implode(__(', '), $about));
        }

        return array_slice(array_values(array_unique($lines)), 0, self::MAX_EXTRA);
    }

    /**
     * @param  array<string, string|null>  $facts
     * @return list<string>
     */
    private static function labelled(array $facts): array
    {
        $facts = array_filter($facts, fn (?string $value) => $value !== null && $value !== '');

        return array_map(fn (string $label, string $value) => "{$label}: {$value}", array_keys($facts), array_values($facts));
    }
}
