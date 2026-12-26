<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Customers\CustomerPhone;
use App\Domain\Customers\CustomerService;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AllocationLines;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Shared\Reason;
use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use App\Support\ShareFraction;
use App\Support\Text;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;

/** Turns what was typed or chosen into the stored answer. A stored answer goes through it unchanged, or is refused. */
final readonly class FieldReader
{
    public function __construct(private DraftChoices $choices, private DraftCustomers $customers) {}

    public function read(DraftField $field, mixed $input, Answers $answers): mixed
    {
        if (! $field->required && ($input === null || (is_string($input) && Text::optional($input, $field->name, PHP_INT_MAX) === null))) {
            return null;
        }
        if ($field->option('clearable') === true && $input === Answers::CLEAR) {
            return $input;
        }

        return match ($field->kind) {
            FieldKind::Customer => $this->customers->read($input, $answers->customer($field->name), $field->option('existing') === true),
            FieldKind::Phone => $this->phone($field, self::string($input)),
            FieldKind::Name => Text::required(self::string($input), $field->name, $field->option('max') ?? CustomerService::MAX_NAME),
            FieldKind::Text => Text::required(self::string($input), $field->name, $field->option('max') ?? Text::MAX_NOTES),
            FieldKind::Reason => Reason::required(self::string($input)),
            FieldKind::Money => Money::parsePositive(self::amount($input))->piasters,
            FieldKind::MoneyOrZero => Money::parseNonNegative(self::amount($input))->piasters,
            FieldKind::Weight => WeightKg::parse(is_int($input) ? sprintf('%d.%02d', intdiv($input, 100), abs($input % 100)) : self::string($input))->centiKg,
            FieldKind::Share => (is_int($input) ? ShareFraction::fromUnits($input) : ShareFraction::parse(self::string($input)))->units(),
            FieldKind::Count => self::count($input, $field->option('min') ?? 0, $field->option('max') ?? FarmService::MAX_AGREED_COUNT),
            FieldKind::Date => self::date(self::string($input)),
            FieldKind::Method => PaymentMethod::tryFrom(self::string($input))->value ?? throw new InvalidAnswer,
            FieldKind::Category => OutflowCategory::tryFrom(self::string($input))->value ?? throw new InvalidAnswer,
            FieldKind::YesNo => is_bool($input) ? $input : throw new InvalidAnswer,
            FieldKind::FarmOwner => $this->farmOwner($field, $input, $answers),
            FieldKind::Target => $this->target($field, $input, $answers),
            FieldKind::Lines => $this->lines($field, $input, $answers),
            FieldKind::File => throw new InvalidAnswer,
            default => $this->record($field, $input, $answers),
        };
    }

    private function record(DraftField $field, mixed $input, Answers $answers): int
    {
        if ($input === 0 && $field->option('none') === true) {
            return 0;
        }

        return is_int($input) && $this->choices->has($field, $input, $answers) ? $input : throw new InvalidAnswer;
    }

    private function phone(DraftField $field, string $input): string
    {
        $phone = PhoneNormalizer::normalize($input);
        $e164 = $phone->e164 ?? throw InvalidPhone::because((string) $phone->error, $input);
        $owner = $field->option('free') === true ? CustomerPhone::query()->where('phone_e164', $e164)->value('customer_id') : null;

        return $owner === null ? $e164 : throw new PhoneAlreadyRegistered($e164, $owner);
    }

    /** @return array{id: int}|array{name: string} */
    private function farmOwner(DraftField $field, mixed $input, Answers $answers): array
    {
        $id = is_array($input) ? $input['id'] ?? null : $input;
        if (is_int($id)) {
            return $this->choices->has($field, $id, $answers) ? ['id' => $id] : throw new InvalidAnswer;
        }

        return ['name' => Text::required(self::string(is_array($input) ? $input['name'] ?? '' : $input), $field->name, FarmService::MAX_NAME)];
    }

    /** @return array<string, mixed> */
    private function target(DraftField $field, mixed $input, Answers $answers): array
    {
        if (! is_array($input) || ! $this->choices->hasTarget($field, $input, $answers)) {
            throw new InvalidAnswer;
        }

        return array_intersect_key($input, array_flip(['reservation', 'order', 'installment']));
    }

    /** @return list<array<string, mixed>> */
    private function lines(DraftField $field, mixed $input, Answers $answers): array
    {
        if (! is_array($input)) {
            throw new InvalidAnswer;
        }
        $lines = [];
        foreach (array_values($input) as $row) {
            $amount = is_array($row) ? $row['amount'] ?? null : null;
            $lines[] = [...$this->target($field, $row, $answers), 'amount' => $amount === null ? null : Money::parsePositive(self::amount($amount))->piasters];
        }
        $total = $answers->money('amount');
        if ($total !== null) {
            $typed = Money::sum(array_map(fn (array $line) => Money::fromPiasters((int) $line['amount']), $lines));
            if ($typed->exceeds($total)) {
                throw new AllocationExceedsPayment;
            }
            AllocationLines::resolve($total, $answers->with($field->name, $lines)->lines($field->name) ?? []);
        }

        return $lines;
    }

    private static function count(mixed $input, int $min, int $max): int
    {
        $typed = is_int($input) ? (string) $input : Digits::fromInput(self::string($input));
        if (preg_match('/^\d{1,9}$/D', $typed) !== 1 || (int) $typed < $min || (int) $typed > $max) {
            throw InvalidValue::count($typed, $max);
        }

        return (int) $typed;
    }

    private static function date(string $input): string
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $input) : null;

        return $date?->toDateString() === $input ? $input : throw InvalidValue::date($input);
    }

    private static function amount(mixed $input): string
    {
        return is_int($input) ? Money::fromPiasters($input)->format() : self::string($input);
    }

    private static function string(mixed $input): string
    {
        return is_string($input) ? $input : throw new InvalidAnswer;
    }
}
