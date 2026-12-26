<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Domain\Customers\CustomerService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\Reservation;
use App\Models\User;
use App\Presentation\DraftSummary;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Support\Phone\PhoneNormalizer;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Facts;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use App\Telegram\Screens\ScreenCode;
use App\Telegram\Screens\ScreenRegistry;
use Illuminate\Database\Eloquent\Model;

/** What someone sees before and after they confirm. */
final readonly class ReviewCard
{
    public function __construct(private DraftSummary $summary, private Facts $facts, private BalanceService $balances, private ScreenRegistry $screens) {}

    public function for(OperationDraft $draft, ?string $notice = null): Message
    {
        $lines = array_map(fn (array $line) => "{$line['label']}: {$line['value']}", $this->summary->lines($draft));
        $notices = $this->summary->notices($draft);
        $isOtherSeason = $draft->season !== null && ! $draft->season->is_current;
        $card = new Message(implode("\n", [
            DraftText::type($draft->type).($draft->season === null ? '' : ' — '.$draft->season->name),
            ...($isOtherSeason ? [__('This is not the current season.')] : []),
            '',
            ...$lines,
            ...($notices === [] ? [] : ['', ...$notices]),
        ]), Rows::of([
            $draft->receipt_missing ? Button::draft(__('Without a receipt'), DraftAction::WithoutReceipt, $draft) : Button::draft(__('Confirm'), DraftAction::Confirm, $draft),
            Button::draft(__('Edit'), DraftAction::Edit, $draft),
            Button::draft(__('Cancel'), DraftAction::Cancel, $draft),
            $draft->source_text === null ? null : Button::draft(__('Another kind of operation'), DraftAction::OtherKind, $draft),
        ]));

        return $notice === null ? $card : $card->above($notice);
    }

    /** Asks about one warning. Nothing is saved until the answer. */
    public function warning(OperationDraft $draft, DraftWarning $warning, string $message): Message
    {
        return new Message($message, [
            [Button::draft($warning === DraftWarning::PossibleDuplicate ? __('Yes, it is another payment') : __('Yes, it is the same receipt'), DraftAction::Accept, $draft, $warning->value)],
            [Button::draft(__('Back'), DraftAction::View, $draft)],
        ]);
    }

    public function saved(OperationDraft $draft, User $user): Message
    {
        $records = $this->records($draft);
        $references = implode(' / ', array_column($draft->result['records'] ?? [], 'reference'));
        $subject = array_find($records, fn (Model $r) => ! $r instanceof FinancialTransaction);
        $transaction = array_find($records, fn (Model $r) => $r instanceof FinancialTransaction);
        $others = array_filter($records, fn (Model $r) => ! $r instanceof FinancialTransaction);

        return new Message(implode("\n", [
            '✅ '.__('Saved').' — '.$references,
            DraftText::type($draft->type).($transaction === null || ! $draft->given()->has('amount') ? '' : ': '.Show::money($transaction->amount)),
            '',
            ...match (true) {
                count($others) > 1 => array_map($this->oneLine(...), array_values($others)),
                default => ($subject ?? $transaction) === null ? [] : $this->facts->of($subject ?? $transaction),
            },
            ...($transaction === null ? [] : $this->credit($transaction)),
        ]), [...$this->phoneButtons($draft), ...$this->next($draft, $user, $records, $subject ?? $transaction)]);
    }

    /** @return list<string> numbers of the message that belong to nobody yet */
    public function newPhones(OperationDraft $draft): array
    {
        $customer = $this->customer($draft);
        $answer = $draft->given()->customer('payer') ?? $draft->given()->customer('customer');
        if ($customer === null || $answer === null || $customer->phones()->count() >= CustomerService::MAX_PHONES) {
            return [];
        }

        return array_values(array_filter($answer->extraPhones, fn (string $phone) => ! CustomerPhone::query()->where('phone_e164', PhoneNormalizer::normalize($phone)->e164)->exists()));
    }

    /** The customer of a saved operation. */
    public function customer(OperationDraft $draft): ?Customer
    {
        foreach ($this->records($draft) as $record) {
            $customer = $record instanceof Customer ? $record : ($record instanceof FinancialTransaction || $record instanceof Reservation ? $record->customer : null);
            if ($customer !== null) {
                return $customer;
            }
        }

        return null;
    }

    /** @return list<list<Button>> */
    private function phoneButtons(OperationDraft $draft): array
    {
        $phones = $this->newPhones($draft);

        return Rows::of(array_map(fn (int $i, string $phone) => Button::draft(__('Add the number :phone', ['phone' => $phone]), DraftAction::AddPhone, $draft, (string) $i), array_keys($phones), $phones), 1);
    }

    /**
     * What can be done with the saved records now.
     *
     * @param  list<Model>  $records
     * @return list<list<Button>>
     */
    private function next(OperationDraft $draft, User $user, array $records, ?Model $subject): array
    {
        $open = fn (Model $r): ?Button => ($code = ScreenCode::forRecord($r)) === null ? null : Button::open(self::label($r), $code, (int) $r->getKey());
        $others = array_values(array_filter($records, fn (Model $r) => $r !== $subject));
        $main = $subject === null ? null : ScreenCode::forRecord($subject);
        if ($main === null || count(array_filter($records, fn (Model $r) => ! $r instanceof FinancialTransaction)) > 1) {
            return [...Rows::of(array_map($open, $records)), [Button::menu()]];
        }
        $isCredit = $draft->type === DraftType::ReservationCancel && $subject instanceof Reservation && ! $this->balances->available($subject)->isZero();

        return [
            ...($isCredit ? [[Button::open(__('Leave it as credit'), ScreenCode::Reservation, $subject->id)]] : []),
            ...Rows::of(array_map($open, $others)),
            ...$this->screens->show($user, $main, (int) $subject->getKey())->rows,
        ];
    }

    private static function label(Model $record): string
    {
        return (string) ($record->getAttribute('reference') ?? $record->getAttribute('name'));
    }

    public function cancelled(): Message
    {
        return new Message(__('This operation was cancelled. Nothing was saved.'), [[Button::menu()]]);
    }

    /** @return list<Model> as they are now */
    private function records(OperationDraft $draft): array
    {
        return array_values(array_filter(array_map(
            fn (array $row): ?Model => (Posted::TYPES[$row['type']])::query()->find($row['id']),
            $draft->result['records'] ?? [],
        )));
    }

    private function oneLine(Model $record): string
    {
        return '• '.($record instanceof Reservation ? Show::join($record->reference, $record->customer->name, Show::reservationSettlement($this->balances->reservation($record))) : DraftText::choice($record));
    }

    /** @return list<string> */
    private function credit(FinancialTransaction $transaction): array
    {
        $isPayment = $transaction->customer !== null && ! $transaction->isReversed();
        $credit = $isPayment ? $this->balances->customerCredit($transaction->customer->id, $transaction->season_id) : null;

        return $credit === null || $credit->isZero() ? [] : ['', __('Credit for the customer :amount', ['amount' => Show::money($credit)])];
    }
}
