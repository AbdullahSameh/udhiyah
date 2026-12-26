<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\CustomerAnswer;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasImpact;
use App\Domain\Drafts\HasSplit;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\OperationRegistry;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmPriceChangeImpact;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\WeightChangeImpact;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\BalanceService;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\PriceChangeImpact;
use App\Domain\Seasons\SeasonPriceField;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;

/** What someone reads before they confirm an operation: the answers, and what follows from them. */
final readonly class DraftSummary
{
    private const int MAX_IMPACT_LINES = 10;

    public function __construct(private DraftService $drafts, private OperationRegistry $operations, private BalanceService $balances) {}

    /** @return list<array{label: string, value: string}> one per answered field */
    public function lines(OperationDraft $draft): array
    {
        $given = $draft->given();
        $original = $draft->type === DraftType::Correction && $given->has('transaction')
            ? new Answers($this->operations->for($draft->type)->prefill($given), $given->seasonId) : null;
        $lines = [];
        foreach ($this->drafts->fieldsOf($draft) as $field) {
            $value = match (true) {
                $field->kind === FieldKind::Season, $field->kind === FieldKind::File => null,
                $field->kind === FieldKind::Lines => $this->split($draft, $given),
                default => DraftText::value($field, $given),
            };
            if ($value !== null) {
                $before = $original === null ? $this->current($draft->type, $field, $given) : $this->correctedFrom($field, $given, $original);
                $value = $before === null || $before === $value ? $value : Show::change($before, $value);
            } elseif ($field->option('volatile') === true && $given->knows($field->name) && $field->kind !== FieldKind::Lines) {
                $value = '—';
            }
            if ($value !== null) {
                $lines[] = ['label' => DraftText::label($draft->type, $field->name), 'value' => $value];
            }
        }

        return $lines;
    }

    /** @return list<string> */
    public function notices(OperationDraft $draft): array
    {
        $given = $draft->given();
        $receipts = $draft->attachments()->count();

        return [
            ...$this->aboutCustomer($given->customer('payer') ?? $given->customer('customer')),
            ...$this->aboutMoney($draft->type, $given),
            ...$this->impact($draft, $given),
            ...($receipts === 0 ? [] : [__('Receipts: :count', ['count' => $receipts])]),
            ...($receipts > 0 && ! $this->drafts->acceptsReceipts($draft) ? [__('The photo will not be kept: receipts are kept only with a payment.')] : []),
            ...($draft->receipt_missing ? [__('The receipt did not arrive. Send it again, or continue without it.')] : []),
        ];
    }

    /** Who paid for what, and what is left over. */
    private function split(OperationDraft $draft, Answers $given): ?string
    {
        $operation = $draft->type === null ? null : $this->operations->for($draft->type);
        if (! $operation instanceof HasSplit || ! $given->has('amount') || ! ($given->has('payer') || $given->has('farm'))
            || (! $given->knows('lines') && in_array('lines', array_map(fn (DraftField $f) => $f->name, $this->drafts->missing($draft)), true))) {
            return null;
        }
        $lines = $operation->split($given);
        $rest = Money::fromPiasters((int) $given->int('amount'))->minus(Money::sum(array_map(fn (AllocationLine $l) => $l->amount, $lines)));
        $texts = array_map(fn (AllocationLine $l) => '• '.DraftText::choice($l->target).': '.Show::money($l->amount)
            .($draft->type === DraftType::Correction ? '' : $this->before($l)), $lines);
        if (! $rest->isZero()) {
            $texts[] = '• '.($given->has('farm') ? __('Paid but on no order') : __('Credit of the customer')).': '.Show::money($rest);
        }

        return "\n".implode("\n", $texts);
    }

    /** What the reservation or order looked like until now, and what is left after this payment. */
    private function before(AllocationLine $line): string
    {
        if ($line->target instanceof Reservation) {
            $balance = $this->balances->reservation($line->target);
            [$paid, $after] = [$balance->netPaid, $balance->balance()?->minus($line->amount)];
        } else {
            $balance = $this->balances->farmOrder($line->target instanceof FarmInstallment ? $line->target->order : $line->target);
            [$paid, $after] = [$balance->paid, $balance->balance()?->minus($line->amount)];
        }

        return ' ('.__('paid before: :amount', ['amount' => Show::money($paid)]).($after === null ? '' : __(', ').match (true) {
            $after->isZero() => __('Paid in full'),
            $after->isNegative() => __('overpaid :amount', ['amount' => Show::money($after->negated())]),
            default => __('remaining :amount', ['amount' => Show::money($after)]),
        }).')';
    }

    /** What the changed value is now. Null when there is none, or nothing is replaced. */
    private function current(?DraftType $type, DraftField $field, Answers $given): ?string
    {
        $cow = fn (): ?Cow => $given->record('cow', Cow::class);

        return match ([$type, $field->name]) {
            [DraftType::ReservationShare, 'share'] => ($r = $given->record('reservation', Reservation::class)) === null ? null : Show::share($r->share()),
            [DraftType::CustomerRename, 'name'] => $given->record('customer', Customer::class)?->name,
            [DraftType::GroupAssignCow, 'cow'] => ($now = $given->record('group', CowGroup::class)?->activeCow) === null ? null : DraftText::choice($now),
            [DraftType::FarmOrderCount, 'count'] => ($order = $given->record('order', FarmOrder::class)) === null ? null : (string) $order->agreed_count,
            [DraftType::CowTag, 'tag'] => $cow()?->tag,
            [DraftType::CowWeight, 'weight'] => $cow()?->weight_kg === null ? null : Show::weight($cow()->weight_kg),
            [DraftType::SellingPrice, 'price'] => ($price = $given->season()?->price(SeasonPriceField::SellingPrice)) === null ? null : Show::money($price),
            [DraftType::SlaughterFee, 'fee'] => ($fee = $given->season()?->price(SeasonPriceField::SlaughterFee)) === null ? null : Show::fee($fee),
            [DraftType::FarmPrice, 'price'] => $this->farmPrice($given),
            [DraftType::KeptAmount, 'amount'] => ($kept = $given->record('reservation', Reservation::class)?->kept_amount) === null || $kept->isZero() ? null : Show::money($kept),
            default => null,
        };
    }

    private function farmPrice(Answers $given): ?string
    {
        $farm = $given->record('farm', Farm::class);
        $price = $farm === null || $given->seasonId === null ? null : FarmSeasonPrice::forFarm($given->seasonId, $farm->id)->purchase_price_per_kg;

        return $price === null ? null : Show::money($price);
    }

    private function correctedFrom(DraftField $field, Answers $given, Answers $original): ?string
    {
        if (in_array($field->kind, [FieldKind::Lines, FieldKind::Transaction, FieldKind::Reason], true)) {
            return null;
        }
        if ($field->kind === FieldKind::Customer) {
            $before = $original->int($field->name);

            return $before === null || $before === $given->id($field->name) ? null : DraftText::value($field, $original->with($field->name, ['id' => $before]));
        }

        return DraftText::value($field, $original) ?? '—';
    }

    /** @return list<string> */
    private function aboutCustomer(?CustomerAnswer $answer): array
    {
        if ($answer === null || $answer->ask !== null) {
            return [];
        }
        $extra = array_map(fn (string $phone) => __('The number :phone is not registered. You can add it to this customer after saving.', ['phone' => PhoneNormalizer::toLocal($phone)]), $answer->extraPhones);
        if ($answer->isNew()) {
            return [__('New customer')];
        }
        $saved = Customer::query()->find($answer->id);

        return $answer->givenName === null || $saved === null ? $extra
            : [__('The number belongs to :saved, but the name written is :given. The saved name stays.', ['saved' => $saved->name, 'given' => $answer->givenName]), ...$extra];
    }

    /** @return list<string> what was paid so far on what this operation is about */
    private function aboutMoney(?DraftType $type, Answers $given): array
    {
        if (! in_array($type, [DraftType::Refund, DraftType::KeptAmount, DraftType::MoveMoney, DraftType::ReservationCancel, DraftType::ReservationShare, DraftType::Allocate], true)) {
            return [];
        }
        $lines = [];
        foreach ([$given->record('reservation', Reservation::class), $given->target('from'), $given->target('to'), $given->target('target')] as $target) {
            if ($target instanceof Reservation) {
                $balance = $this->balances->reservation($target);
                $lines[] = $target->reference.' — '.__('Paid').' '.Show::money($balance->netPaid).__(', ').Show::reservationSettlement($balance);
            } elseif ($target !== null) {
                $target = $target instanceof FarmInstallment ? $target->order : $target;
                $balance = $this->balances->farmOrder($target);
                $lines[] = $target->reference.' — '.__('Paid').' '.Show::money($balance->paid).__(', ').Show::farmOrderSettlement($balance);
            }
        }
        $customer = $given->id('customer');
        if ($type === DraftType::Refund && $customer !== null && $given->int('reservation') === 0 && $given->seasonId !== null) {
            $lines[] = __('Credit for the customer :amount', ['amount' => Show::money($this->balances->customerCredit($customer, $given->seasonId))]);
        }
        if ($type === DraftType::ReservationCancel) {
            $lines[] = __('The place in the group becomes free and the customer owes nothing for this reservation. This cannot be undone.');
        }

        return $lines;
    }

    /** @return list<string> */
    private function impact(OperationDraft $draft, Answers $given): array
    {
        $operation = $draft->type === null ? null : $this->operations->for($draft->type);
        $impact = $operation instanceof HasImpact ? $operation->impact($given) : null;
        $lines = match (true) {
            $impact instanceof PriceChangeImpact => ImpactLines::season($impact),
            $impact instanceof FarmPriceChangeImpact => ImpactLines::farm($impact),
            $impact instanceof WeightChangeImpact => ImpactLines::weight($impact),
            default => null,
        };
        if ($lines === null) {
            return [];
        }
        $rest = count($lines) - self::MAX_IMPACT_LINES;

        return [
            $lines === [] ? __('No amount changes.') : __('What will change (:count)', ['count' => count($lines)]).':',
            ...array_map(fn (string $line) => "• {$line}", array_slice($lines, 0, self::MAX_IMPACT_LINES)),
            ...($rest > 0 ? [__('and :count more', ['count' => $rest])] : []),
        ];
    }
}
