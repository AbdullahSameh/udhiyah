<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\InstallmentBalance;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupMember;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonPriceField;
use App\Domain\Seasons\SeasonService;
use App\Presentation\DraftText;
use App\Presentation\Show;
use Illuminate\Database\Eloquent\Model;

/** What the bot writes about something that is saved. Every amount comes from the same services as in the panel. */
final readonly class Facts
{
    public function __construct(
        private BalanceService $balances,
        private ChargeCalculator $calculator,
        private GroupAllocationService $groups,
        private FarmService $farms,
        private SeasonService $seasons,
    ) {}

    /** @return list<string> */
    public function of(Model $record): array
    {
        return match (true) {
            $record instanceof Reservation => $this->reservation($record),
            $record instanceof Customer => $this->customer($record, $this->seasons->current()),
            $record instanceof FinancialTransaction => $this->transaction($record),
            $record instanceof CowGroup => $this->group($record),
            $record instanceof Farm => $this->farm($record, $this->seasons->current()),
            $record instanceof FarmOrder => $this->farmOrder($record),
            $record instanceof Cow => $this->cow($record),
            $record instanceof Season => $this->prices($record),
            default => [],
        };
    }

    /** @return list<string> */
    public function reservation(Reservation $r): array
    {
        $balance = $this->balances->reservation($r);
        $group = $r->activeMembership?->group;

        return self::lines([
            Show::join($r->reference, $r->customer->name),
            $r->isActive() ? null : [__('Status'), Show::reservationStatus($r->status).' — '.$r->cancel_reason],
            [__('Share'), Show::share($r->share())],
            [__('On behalf of'), $r->beneficiary_name],
            [__('Group'), $group === null ? ($r->isActive() ? __('Not in a group yet') : null) : Show::join($group->reference, $group->activeCow?->reference)],
            [__('Notes'), $r->notes],
            '',
            ...($r->isActive() ? [
                [__('Cow share'), Show::charge($balance->charge->cowShare)],
                [__('Slaughtering fee'), Show::charge($balance->charge->slaughterFee)],
                [__('Total'), Show::charge($balance->charge->total())],
            ] : []),
            [__('Paid'), Show::money($balance->netPaid)],
            $r->kept_amount->isZero() ? null : [__('Kept'), Show::money($r->kept_amount).' — '.$r->kept_reason],
            self::first(Show::reservationSettlement($balance)),
        ]);
    }

    /** @return list<string> */
    public function customer(Customer $c, ?Season $season): array
    {
        $summary = $season === null ? null : $this->balances->customer($c, $season);

        return self::lines([
            Show::join($c->name, $c->reference),
            [__('Mobile number'), implode(__(', '), $c->phones()->orderByDesc('is_primary')->orderBy('id')->get()->map(fn (CustomerPhone $p) => $p->local())->all())],
            [__('Notes'), $c->notes],
            ...($summary === null || $season === null ? [] : [
                '',
                __('Money in :season', ['season' => $season->name]),
                ...array_map(fn (ReservationBalance $b) => '• '.Show::join($b->reservation->reference, Show::share($b->reservation->share()), Show::reservationSettlement($b)),
                    array_values(array_filter($summary->reservations, fn (ReservationBalance $b) => $b->reservation->isActive() || ! $b->netPaid->isZero()))),
                [__('Total'), Show::sum($summary->hasFinal(), $summary->total())],
                [__('Paid'), Show::money($summary->netPaid())],
                [__('Remaining'), Show::sum($summary->hasFinal(), $summary->remaining())],
                $summary->overpaid()->isZero() ? null : [__('Overpaid'), Show::money($summary->overpaid())],
                $summary->notFinalCount() === 0 ? null : __('Reservations without a final amount: :count', ['count' => $summary->notFinalCount()]),
                $summary->creditOnCancelled()->isZero() ? null : [__('Credit on cancelled reservations'), Show::money($summary->creditOnCancelled())],
                [__('Paid but on no reservation'), Show::money($summary->unallocatedCredit)],
            ]),
        ]);
    }

    /** @return list<string> */
    public function transaction(FinancialTransaction $tx): array
    {
        $allocations = $tx->activeAllocations()->with(['reservation.customer', 'farmOrder.farm', 'installment.order'])->orderBy('id')->get();
        $covers = array_values($allocations->map(fn (PaymentAllocation $p) => '• '.DraftText::choice($p->target()).': '.Show::money($p->amount))->all());

        return self::lines([
            Show::join($tx->reference, Show::transactionType($tx->type)),
            [__('Amount'), Show::money($tx->amount)],
            [__('Customer'), $tx->customer?->name],
            [__('Farm'), $tx->farm?->name],
            [__('Kind of expense'), $tx->outflow_category === null ? null : Show::outflowCategory($tx->outflow_category)],
            [__('Paid to'), $tx->payee_text],
            [__('What it was for'), $tx->reason],
            [__('Payment method'), $tx->method === null ? null : Show::paymentMethod($tx->method)],
            [$tx->toAccount === null ? __('Account') : __('From account'), $tx->account->name],
            [__('To account'), $tx->toAccount?->name],
            [__('Date'), $tx->occurred_on->toDateString()],
            [__('Who handed it over'), $tx->paid_by_note],
            [__('Number on the receipt'), $tx->external_ref],
            [__('Season'), $tx->season->name],
            [__('Receipts'), (string) $tx->receipts()->count()],
            $covers === [] ? null : __('What it pays for').':',
            ...$covers,
            ! in_array($tx->type, [TransactionType::CustomerPayment, TransactionType::FarmPayment], true) || $tx->isReversed() || $tx->unallocated()->isZero() ? null
                : [__('On no reservation or order'), Show::money($tx->unallocated())],
            $tx->correctionOf === null ? null : __('Corrects :reference', ['reference' => $tx->correctionOf->reference]),
            $tx->reverses === null ? null : __('Reverses :reference', ['reference' => $tx->reverses->reference]),
            $tx->reversedBy === null ? null : __('Reversed by :reference', ['reference' => $tx->reversedBy->reference]),
            $tx->correctedBy === null ? null : __('Replaced by').': '.$tx->correctedBy->reference,
        ]);
    }

    /** @return list<string> */
    public function group(CowGroup $g): array
    {
        $state = $this->groups->state($g);
        $members = $g->activeMembers()->with('reservation.customer')->orderBy('id')->get();
        $notCharged = $this->calculator->groupSplit($g)->fee?->open;

        return self::lines([
            Show::join($g->reference, Show::groupStatus($g->status)),
            ...array_values($members->map(fn (GroupMember $m) => '• '.DraftText::choice($m))->all()),
            [__('Participants'), Show::outOf($state->participants, GroupAllocationService::MAX_PARTICIPANTS)],
            [__('Not booked yet'), Show::units($state->availableUnits)],
            [__('Cow'), $g->activeCow === null ? __('The group has no cow yet') : DraftText::choice($g->activeCow)],
            $notCharged === null || $notCharged->isZero() ? null : [__('Slaughtering fee for places not booked'), Show::money($notCharged)],
            [__('Notes'), $g->notes],
        ]);
    }

    /** @return list<string> */
    public function farm(Farm $f, ?Season $season): array
    {
        $summary = $season === null ? null : $this->balances->farm($f, $season);

        return self::lines([
            Show::join($f->name, $f->owner->name),
            [__('Phone'), $f->owner->phone],
            [__('Location'), $f->location],
            ...($summary === null || $season === null ? [] : [
                '',
                __('Money in :season', ['season' => $season->name]),
                [__('Farm price per kg'), Show::money(FarmSeasonPrice::forFarm($season->id, $f->id)->purchase_price_per_kg)],
                ...array_map(fn ($b) => '• '.Show::join($b->order->reference, Show::farmOrderSettlement($b)), $summary->orders),
                [__('Total for the farm'), Show::sum($summary->hasFinal(), $summary->payable())],
                [__('Paid'), Show::money($summary->paid())],
                [__('Remaining'), Show::sum($summary->hasFinal(), $summary->remaining())],
                $summary->overpaid()->isZero() ? null : [__('Overpaid'), Show::money($summary->overpaid())],
                $summary->unallocated->isZero() ? null : [__('Paid but on no order'), Show::money($summary->unallocated)],
            ]),
        ]);
    }

    /** @return list<string> */
    public function farmOrder(FarmOrder $o): array
    {
        $counts = $this->farms->counts($o);
        $balance = $this->balances->farmOrder($o);
        $installments = $this->balances->installments($o->installments()->orderBy('seq')->get());

        return self::lines([
            Show::join($o->reference, $o->farm->name),
            [__('Agreed cows'), (string) $counts->agreed],
            [__('Registered cows'), (string) $counts->registered],
            [__('Remaining cows'), (string) $counts->remaining],
            [__('Farm price per kg'), Show::money($o->agreedPrice())],
            [__('Total for the farm'), Show::charge($balance->payable)],
            $balance->payable->isFinalized() ? null : [__('Value of the cows weighed so far'), Show::money($this->calculator->farmOrderWeighedValue($o))],
            [__('Paid'), Show::money($balance->paid)],
            self::first(Show::farmOrderSettlement($balance)),
            $installments === [] ? null : __('Installments').':',
            ...array_values(array_map(fn (InstallmentBalance $i) => '• '.Show::join(__('Installment :number', ['number' => $i->installment->seq]), $i->installment->due_on?->toDateString(),
                $i->installment->planned_amount === null ? null : Show::money($i->installment->planned_amount), __('Paid').' '.Show::money($i->paid)), $installments)),
            [__('Notes'), $o->notes],
        ]);
    }

    /** @return list<string> */
    public function cow(Cow $c): array
    {
        $group = $c->activeAssignment === null ? null : CowGroup::query()->find($c->activeAssignment->group_id);

        return self::lines([
            Show::join($c->reference, $c->farm->name),
            $c->isRemoved() ? [__('Removed because'), $c->removed_reason] : null,
            [__('Tag number'), $c->tag ?? '—'],
            [__('Weight'), Show::weight($c->weight_kg)],
            [__('Farm order'), $c->order->reference],
            [__('Group'), $group->reference ?? '—'],
            [__('Paid to the farm'), Show::charge($this->calculator->cowPurchaseValue($c))],
            [__('Selling value'), Show::charge($this->calculator->cowSellingValue($c))],
        ]);
    }

    /** @return list<string> */
    public function prices(Season $s): array
    {
        $farms = $s->farmPrices()->with('farm')->get()->filter(fn (FarmSeasonPrice $p) => $p->purchase_price_per_kg !== null);

        return self::lines([
            __('Season prices').' — '.$s->name,
            ...array_map(fn (SeasonPriceField $f) => [Show::seasonPriceField($f), Show::seasonPrice($f, $s->price($f))], SeasonPriceField::cases()),
            $farms->isEmpty() ? null : __('Farm prices').':',
            ...array_values($farms->map(fn (FarmSeasonPrice $p) => '• '.$p->farm->name.': '.Show::money($p->purchase_price_per_kg))->all()),
        ]);
    }

    /** "remaining …" alone on a line starts with a capital letter. */
    private static function first(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * @param  list<string|array{string, ?string}|null>  $lines  a text, a label with its value, or nothing
     * @return list<string>
     */
    private static function lines(array $lines): array
    {
        $texts = [];
        foreach ($lines as $line) {
            if (is_string($line)) {
                $texts[] = $line;
            } elseif ($line !== null && $line[1] !== null && $line[1] !== '') {
                $texts[] = "{$line[0]}: {$line[1]}";
            }
        }

        return $texts;
    }
}
