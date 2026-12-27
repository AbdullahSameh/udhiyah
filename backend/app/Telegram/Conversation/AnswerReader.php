<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\CustomerAnswer;
use App\Domain\Drafts\DraftChoices;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\BusinessDate;
use App\Presentation\DraftText;
use App\Support\ArabicText;
use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Turns what was typed or pressed into something FieldReader understands. FieldReader decides whether it is allowed. */
final readonly class AnswerReader
{
    public const string SKIP = 'skip';

    public const string CLEAR = 'clear';

    /** A new customer with the name that was searched for. */
    public const string AS_NEW = 'new';

    /** Both numbers belong to the new customer. */
    public const string BOTH = 'both';

    public const string NOWHERE = 'none';

    public function __construct(private MessageReader $messages, private DraftChoices $choices) {}

    public function typed(DraftField $field, string $text, Answers $given): Typed
    {
        return match ($field->kind) {
            FieldKind::Customer => $this->customer($field, $text, $given->customer($field->name)),
            FieldKind::Money, FieldKind::MoneyOrZero => Typed::value($this->amount($text)),
            FieldKind::Weight => Typed::value(MessageReader::withoutKg($text)),
            FieldKind::Share => Typed::value($this->messages->read($text)->share?->units() ?? $text),
            FieldKind::Date => Typed::value(DateReader::read($text, BusinessDate::today(), $field->option('future') === true)),
            FieldKind::Count, FieldKind::Phone, FieldKind::Name, FieldKind::Text, FieldKind::Reason, FieldKind::FarmOwner => Typed::value($text),
            FieldKind::Method => Typed::value($this->messages->read($text)->method->value ?? $this->byLabel($field, $text, $given)),
            FieldKind::YesNo => Typed::value(match (ArabicText::normalizeForComparison($text)) {
                ArabicText::normalizeForComparison(__('Yes')) => true,
                ArabicText::normalizeForComparison(__('No')) => false,
                default => throw new InvalidAnswer,
            }),
            FieldKind::File => throw new InvalidAnswer,
            FieldKind::Reservation => $this->reservation($field, $text, $given, fn (Reservation $r) => $r->id),
            FieldKind::Target => $this->target($field, $text, $given, fn ($target) => Answers::ofTarget($target)),
            FieldKind::Lines => $this->target($field, $text, $given, fn ($target) => [[...Answers::ofTarget($target), 'amount' => null]]),
            default => Typed::value($this->byLabel($field, $text, $given)),
        };
    }

    /** True when the whole text is one answer of this kind and nothing else: in the group people also talk (A-43). */
    public function isOnly(FieldKind $kind, string $text): bool
    {
        $facts = $this->messages->read($text);
        $isBare = $facts->phones === [] && $facts->name === null && ! $facts->saysPaid && ! $facts->saysBooked && ! $facts->isUnclear && ! $facts->isQuestion && ! $facts->hasUnreadAmount
            && count((array) preg_split('/\s+/u', trim($text))) <= 2;

        return match ($kind) {
            FieldKind::Customer, FieldKind::Phone => PhoneNormalizer::normalize($text)->isValid(),
            FieldKind::Money, FieldKind::MoneyOrZero => $this->messages->isOnlyAmount($text),
            FieldKind::Share => $isBare && $facts->share !== null && $facts->amounts === [] && $facts->method === null,
            FieldKind::Method => $isBare && $facts->method !== null && $facts->amounts === [] && $facts->share === null,
            FieldKind::Date => self::isDate($text),
            default => false,
        };
    }

    private static function isDate(string $text): bool
    {
        try {
            return DateReader::read($text, BusinessDate::today(), false) !== '';
        } catch (InvalidValue) {
            return false;
        }
    }

    /** A record that is typed while an amount is split over several. */
    public function typedTarget(DraftField $field, string $text, Answers $given): Typed
    {
        return $this->target($field, $text, $given, fn ($target) => $target);
    }

    /** @param string|null $search what the choices were searched with */
    public function pressed(DraftField $field, string $argument, Answers $given, ?string $search): mixed
    {
        if ($argument === self::SKIP) {
            return null;
        }
        if ($argument === self::CLEAR) {
            return Answers::CLEAR;
        }

        return match ($field->kind) {
            FieldKind::Customer => $this->pressedCustomer($argument, $given->customer($field->name), $search),
            FieldKind::Method, FieldKind::Category, FieldKind::Date => $argument,
            // The only amount a button may hold: 0 is a decision, not a figure.
            FieldKind::MoneyOrZero => $argument === '0' ? '0' : throw new InvalidAnswer,
            FieldKind::YesNo => $argument === '1',
            FieldKind::Target => self::targetOf($argument),
            FieldKind::Lines => $argument === self::NOWHERE ? [] : [[...self::targetOf($argument), 'amount' => null]],
            FieldKind::Money, FieldKind::Weight, FieldKind::Count, FieldKind::Phone, FieldKind::Name, FieldKind::Text, FieldKind::Reason, FieldKind::File => throw new InvalidAnswer,
            default => self::id($argument),
        };
    }

    /** "r12", "o3" and "i7" on buttons. */
    public static function targetCode(Reservation|FarmOrder|FarmInstallment $target): string
    {
        return match (true) {
            $target instanceof Reservation => 'r',
            $target instanceof FarmOrder => 'o',
            $target instanceof FarmInstallment => 'i',
        }.$target->id;
    }

    /** @return array<string, int> */
    public static function targetOf(string $code): array
    {
        $kind = ['r' => 'reservation', 'o' => 'order', 'i' => 'installment'][$code[0] ?? ''] ?? throw new InvalidAnswer;

        return [$kind => self::id(substr($code, 1))];
    }

    private static function id(string $argument): int
    {
        return preg_match('/^\d{1,17}$/D', $argument) === 1 ? (int) $argument : throw new InvalidAnswer;
    }

    private function customer(DraftField $field, string $text, ?CustomerAnswer $current): Typed
    {
        $byReference = Customer::findByReference($text);
        if ($byReference !== null) {
            return Typed::value($byReference->id);
        }
        $facts = $this->messages->read($text);
        if ($facts->phones !== []) {
            return Typed::value(['phones' => $facts->phones, 'name' => $facts->name ?? $current?->name]);
        }
        $isName = preg_match('/\p{L}/u', $text) === 1;
        if ($isName && $current?->ask !== CustomerAnswer::ASK_NAME && Customer::query()->matching($text)->exists()) {
            return Typed::search($text);
        }

        return $isName && $field->option('existing') === true ? throw new InvalidAnswer : Typed::value($text);
    }

    private function pressedCustomer(string $argument, ?CustomerAnswer $current, ?string $search): mixed
    {
        $phones = $current->phones ?? [];

        return match (true) {
            $argument === self::AS_NEW => $search ?? throw new InvalidAnswer,
            $argument === self::BOTH => ['phones' => $phones, 'name' => $current?->name, 'both' => true],
            preg_match('/^p(\d)$/D', $argument, $m) === 1 => ['phones' => [$phones[(int) $m[1]] ?? throw new InvalidAnswer], 'name' => $current?->name],
            default => self::id($argument),
        };
    }

    /** "5,000", and also with a word for paying or for thousands. Anything else is refused by FieldReader, as it was typed. */
    private function amount(string $text): string
    {
        // A short phone number is no amount.
        if (preg_match('/^0\d/', Digits::fromInput($text)) === 1) {
            throw new InvalidAnswer;
        }
        try {
            return Money::parseNonNegative($text)->format();
        } catch (InvalidValue) {
            return $this->messages->onlyAmount($text)?->format() ?? $text;
        }
    }

    /** @param callable(Reservation): mixed $value */
    private function reservation(DraftField $field, string $text, Answers $given, callable $value): Typed
    {
        $facts = $this->messages->read($text);
        $search = $facts->phones === [] ? $text : (PhoneNormalizer::normalize($facts->phones[0])->e164 ?? $text);

        /** @var Builder<Reservation> $query */
        $query = $this->choices->for($field, $given, $search);
        $found = $query->limit(2)->get();

        return match ($found->count()) {
            0 => throw new InvalidAnswer,
            1 => Typed::value($value($found->firstOrFail())),
            default => Typed::search($search),
        };
    }

    /** @param callable(mixed): mixed $value */
    private function target(DraftField $field, string $text, Answers $given, callable $value): Typed
    {
        return $field->option('farm') === null
            ? $this->reservation($field, $text, $given, $value)
            : Typed::value($value($this->oneWithLabel($this->choicesOf($field, $given), $text)));
    }

    private function byLabel(DraftField $field, string $text, Answers $given): mixed
    {
        $byReference = match ($field->kind) {
            FieldKind::Group => CowGroup::findByReference($text),
            FieldKind::FarmOrder => FarmOrder::findByReference($text),
            FieldKind::Cow => Cow::findByReference($text),
            FieldKind::Transaction => FinancialTransaction::findByReference($text),
            default => null,
        };
        if ($byReference !== null) {
            return $byReference->getKey();
        }
        // There can be thousands of them, and their labels hold amounts and names.
        if ($field->kind === FieldKind::Transaction) {
            throw new InvalidAnswer;
        }
        $choice = $this->oneWithLabel($this->choicesOf($field, $given), $text);

        return $choice instanceof Model ? $choice->getKey() : $choice->value;
    }

    /** @return list<Model|PaymentMethod|OutflowCategory> */
    private function choicesOf(DraftField $field, Answers $given): array
    {
        $choices = $this->choices->for($field, $given);

        return array_values($choices instanceof Builder ? $choices->get()->all() : $choices);
    }

    /** @param list<Model|PaymentMethod|OutflowCategory> $choices */
    private function oneWithLabel(array $choices, string $text): Model|PaymentMethod|OutflowCategory
    {
        $typed = ArabicText::normalizeForComparison($text);
        $found = $typed === '' ? [] : array_values(array_filter($choices, fn ($choice) => str_contains(ArabicText::normalizeForComparison(DraftText::choice($choice)), $typed)));
        $same = array_values(array_filter($found, fn ($choice) => ArabicText::normalizeForComparison(DraftText::choice($choice)) === $typed));

        return count($same) === 1 ? $same[0] : (count($found) === 1 ? $found[0] : throw new InvalidAnswer);
    }
}
