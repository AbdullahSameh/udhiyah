<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\CustomerAnswer;
use App\Domain\Drafts\DraftChoices;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Shared\BusinessDate;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Support\Phone\PhoneNormalizer;
use App\Support\ShareFraction;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Asks for one answer of an operation. */
final readonly class Wizard
{
    /** Kinds that a message can turn out to be. */
    private const array KINDS = [DraftType::CustomerPayment, DraftType::Reservation, DraftType::FarmPayment, DraftType::OtherOutflow, DraftType::Refund, DraftType::CustomerCreate];

    private const array SHARES = ['1', '1/2', '1/3', '1/4', '1/7', '2/7', '3/7'];

    public function __construct(private DraftService $drafts, private DraftChoices $choices) {}

    public function question(OperationDraft $draft, DraftField $field, int $page = 0, ?string $search = null): Message
    {
        $given = $draft->given();

        $answers = $this->answers($draft, $field, $given, $page, $search);
        $isEmpty = $answers === [] && $search === null && ($field->kind->isRecord() || $field->kind === FieldKind::Target);

        return new Message(
            DraftText::type($draft->type)."\n\n".implode("\n", array_filter([$this->text($draft, $field, $given), $isEmpty ? __('There is nothing to choose from yet.') : $this->hint($field)])),
            [...$answers, ...$this->footer($draft, $field, $given)],
        );
    }

    /** "What kind of operation is this?" */
    public function kinds(OperationDraft $draft): Message
    {
        return new Message(implode("\n\n", array_filter([$draft->source_text === null ? null : "\u{201C}{$draft->source_text}\u{201D}", __('What kind of operation is this?')])), [
            ...Rows::of(array_map(fn (DraftType $type) => Button::draft(DraftText::type($type), DraftAction::Kind, $draft, $type->value), self::KINDS)),
            Rows::of([$draft->type === null ? null : Button::draft(__('Back'), DraftAction::View, $draft), Button::draft(__('Cancel'), DraftAction::Cancel, $draft)])[0],
        ]);
    }

    /** The first question of a correction. An amount that is typed is the right one. */
    public function whatIsWrong(OperationDraft $draft): Message
    {
        $fields = array_values(array_filter($this->drafts->fieldsOf($draft), fn (DraftField $f) => ! in_array($f->kind, [FieldKind::Transaction, FieldKind::Reason], true)));
        $transaction = $draft->given()->record('transaction', FinancialTransaction::class);

        return new Message(implode("\n\n", array_filter([
            DraftText::type($draft->type), $transaction === null ? null : DraftText::choice($transaction), __('What is wrong? Write the right amount, or choose what to correct.'),
        ])), [
            ...Rows::of(array_map(fn (DraftField $f) => Button::draft(DraftText::label($draft->type, $f->name), DraftAction::Ask, $draft, $f->name), $fields)),
            [Button::draft(__('Cancel'), DraftAction::Cancel, $draft)],
        ]);
    }

    /** Every field, also the optional ones. */
    public function fields(OperationDraft $draft): Message
    {
        $fields = array_values(array_filter($this->drafts->fieldsOf($draft), fn (DraftField $f) => ! in_array($f->kind, [FieldKind::File, FieldKind::Season], true)));

        return new Message(DraftText::type($draft->type)."\n\n".__('What do you want to change?'), [
            ...Rows::of(array_map(fn (DraftField $f) => Button::draft(DraftText::label($draft->type, $f->name), DraftAction::Ask, $draft, $f->name), $fields)),
            [Button::draft(__('Back'), DraftAction::View, $draft)],
        ]);
    }

    /**
     * One page of the records or values that can be chosen.
     *
     * @param  Closure(mixed): Button  $button
     * @param  list<string>  $without  codes of targets that are chosen already
     * @return list<list<Button>>
     */
    public function choiceRows(OperationDraft $draft, DraftField $field, int $page, ?string $search, Closure $button, array $without = []): array
    {
        $given = $draft->given();
        $choices = $this->choices->for($field, $given, $search);
        if ($choices instanceof Builder) {
            $payer = $field->option('first');
            // Reservations of other people are found by typing: in the list they would only get in the way.
            if ($field->kind === FieldKind::Lines && $payer !== null && $search === null && (clone $choices)->where('customer_id', $payer)->exists()) {
                $choices->where('customer_id', $payer);
            }
            if ($field->kind === FieldKind::Lines && $without !== []) {
                $choices->whereKeyNot(array_map(fn (string $code) => (int) substr($code, 1), $without));
            }
            $found = $choices->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get()->all();
        } else {
            $free = array_filter($choices, fn (mixed $c) => ! ($c instanceof FarmOrder || $c instanceof FarmInstallment) || ! in_array(AnswerReader::targetCode($c), $without, true));
            $found = array_slice(array_values($free), $page * Rows::PER_PAGE, Rows::PER_PAGE + 1);
        }
        $isShort = in_array($field->kind, [FieldKind::Method, FieldKind::Category], true);

        return [
            ...Rows::of(array_map($button, array_slice(array_values($found), 0, Rows::PER_PAGE)), $isShort ? 2 : 1),
            ...Rows::pages($page, count($found) > Rows::PER_PAGE, fn (string $label, int $to) => Button::draft($label, DraftAction::Page, $draft, "{$field->name}:{$to}")),
        ];
    }

    private function text(OperationDraft $draft, DraftField $field, Answers $given): string
    {
        $customer = $field->kind === FieldKind::Customer ? $given->customer($field->name) : null;
        $label = DraftText::label($draft->type, $field->name);

        return match (true) {
            $customer?->ask === CustomerAnswer::ASK_PHONE => __('What is the mobile number of :name?', ['name' => (string) $customer->name]),
            $customer?->ask === CustomerAnswer::ASK_NAME => __('The number :phone is new. What is the name of the customer?', ['phone' => self::local($customer->phones)]),
            $customer?->ask === CustomerAnswer::ASK_WHICH => __('The numbers belong to two customers. Which one is it?'),
            $customer?->ask === CustomerAnswer::ASK_PHONES => __('Which number belongs to the customer?').' '.self::local($customer->phones),
            $field->kind === FieldKind::Season => __('The current season is closed. Which season is this for?'),
            $field->kind === FieldKind::Customer => __('Which customer? Send the mobile number or the name.'),
            $field->kind === FieldKind::Lines => __('What does it pay for?').' ('.Show::money($given->money('amount')).')',
            $field->kind === FieldKind::Money, $field->kind === FieldKind::MoneyOrZero, $field->kind === FieldKind::Weight, $field->kind === FieldKind::Count => __('How much? (:field)', ['field' => $label]),
            $field->kind === FieldKind::YesNo => __('Did the customer pay something now?'),
            $field->kind === FieldKind::File => __('Send the photo or the PDF file of the receipt.'),
            $field->kind === FieldKind::Reason => __('Why? Write the reason.'),
            $field->kind === FieldKind::Name, $field->kind === FieldKind::Text => __('Write: :field', ['field' => $label]),
            default => __('Choose: :field', ['field' => $label]),
        };
    }

    private function hint(DraftField $field): ?string
    {
        return match (true) {
            $field->kind === FieldKind::Date => __('Or write it, the day first, such as 1/5 or 1/5/2027.'),
            $field->kind === FieldKind::Share => __('Or write another one, such as 2/5.'),
            $field->kind === FieldKind::FarmOwner => __('Or write the name of a new one.'),
            in_array($field->kind, [FieldKind::Reservation, FieldKind::Target], true) && $field->option('farm') === null => __('Or write a name, a mobile number or a reference to search.'),
            $field->kind === FieldKind::Lines && $field->option('farm') === null => __('For someone else, write their name, mobile number or the reference of the reservation.'),
            $field->kind === FieldKind::Transaction => __('Or write its reference, such as TX-0042.'),
            default => null,
        };
    }

    /** @return list<list<Button>> */
    private function answers(OperationDraft $draft, DraftField $field, Answers $given, int $page, ?string $search): array
    {
        $answer = fn (string $label, string|int $value): Button => Button::draft($label, DraftAction::Answer, $draft, "{$field->name}:{$value}");

        return match ($field->kind) {
            FieldKind::Customer => $this->customers($draft, $field, $given->customer($field->name), $page, $search, $answer),
            FieldKind::YesNo => [[$answer(__('Yes'), 1), $answer(__('No'), 0)]],
            FieldKind::Share => Rows::of(array_map(fn (string $s) => $answer(Show::share(ShareFraction::parse($s)), ShareFraction::parse($s)->units()), self::SHARES), 4),
            FieldKind::Date => $field->option('future') === true ? [] : [[$answer(__('Today'), BusinessDate::today()->toDateString()), $answer(__('Yesterday'), BusinessDate::today()->subDay()->toDateString())]],
            FieldKind::MoneyOrZero => $field->name === 'fee' ? [[$answer(__('0 (free)'), 0)]] : [],
            FieldKind::Lines => $this->lines($draft, $field, $given, $page, $search, $answer),
            FieldKind::Money, FieldKind::Weight, FieldKind::Count, FieldKind::Phone, FieldKind::Name, FieldKind::Text, FieldKind::Reason, FieldKind::File => [],
            FieldKind::Target => $this->choiceRows($draft, $field, $page, $search, fn (mixed $c) => $answer(DraftText::choice($c), AnswerReader::targetCode($c))),
            default => [
                ...$this->choiceRows($draft, $field, $page, $search, fn (mixed $c) => $answer(DraftText::choice($c), self::code($c))),
                ...($field->option('none') === true ? [[$answer(__('Credit of the customer'), 0)]] : []),
            ],
        };
    }

    /**
     * @param  Closure(string, string|int): Button  $answer
     * @return list<list<Button>>
     */
    private function customers(OperationDraft $draft, DraftField $field, ?CustomerAnswer $current, int $page, ?string $search, Closure $answer): array
    {
        return match (true) {
            $current?->ask === CustomerAnswer::ASK_WHICH => Rows::of(array_values(Customer::query()->with('primaryPhone')->whereHas('phones', fn ($q) => $q->whereIn('phone_e164', $current->phones))
                ->orderBy('id')->get()->map(fn (Customer $c) => $answer(DraftText::choice($c), $c->id))->all()), 1),
            $current?->ask === CustomerAnswer::ASK_PHONES => Rows::of([
                ...array_map(fn (string $phone, int $i) => $answer(PhoneNormalizer::toLocal($phone), "p{$i}"), $current->phones, array_keys($current->phones)),
                $answer(__('Both numbers'), AnswerReader::BOTH),
            ]),
            $search !== null => [
                ...$this->choiceRows($draft, $field, $page, $search, fn (mixed $c) => $answer(DraftText::choice($c), self::code($c))),
                ...($field->option('existing') === true ? [] : [[$answer(__('New customer').': '.mb_substr($search, 0, 40), AnswerReader::AS_NEW)]]),
            ],
            default => [],
        };
    }

    /**
     * @param  Closure(string, string|int): Button  $answer
     * @return list<list<Button>>
     */
    private function lines(OperationDraft $draft, DraftField $field, Answers $given, int $page, ?string $search, Closure $answer): array
    {
        return [
            ...$this->choiceRows($draft, $field, $page, $search, fn (mixed $c) => $answer(DraftText::choice($c), AnswerReader::targetCode($c))),
            [
                Button::draft(__('Split the amount'), DraftAction::Split, $draft, SplitEditor::START),
                $answer($field->option('farm') === null ? __('Keep it as credit') : __('On no order'), AnswerReader::NOWHERE),
            ],
        ];
    }

    /** @return list<list<Button>> */
    private function footer(OperationDraft $draft, DraftField $field, Answers $given): array
    {
        $answer = fn (string $label, string $value): Button => Button::draft($label, DraftAction::Answer, $draft, "{$field->name}:{$value}");
        $isEditing = $this->drafts->missing($draft) === [] || $this->drafts->correctsNothing($draft);

        return Rows::of([
            $field->option('clearable') === true ? $answer(__('Remove the value'), AnswerReader::CLEAR) : null,
            ! $field->required && $field->kind !== FieldKind::Lines ? $answer($given->has($field->name) ? __('Leave it empty') : __('Skip'), AnswerReader::SKIP) : null,
            $isEditing ? Button::draft(__('Back'), DraftAction::View, $draft) : null,
            ! $isEditing && $draft->source_text !== null ? Button::draft(__('Another kind of operation'), DraftAction::OtherKind, $draft) : null,
            Button::draft(__('Cancel'), DraftAction::Cancel, $draft),
        ]);
    }

    /** The part of the button that says which one was chosen. */
    private static function code(mixed $choice): string|int
    {
        return match (true) {
            $choice instanceof PaymentMethod, $choice instanceof OutflowCategory => $choice->value,
            $choice instanceof Model => $choice->getKey(),
            default => '',
        };
    }

    /** @param list<string> $phones */
    private static function local(array $phones): string
    {
        return implode(__(', '), array_map(PhoneNormalizer::toLocal(...), $phones));
    }
}
