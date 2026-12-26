<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/** The answers of a draft in their stored form, and what they mean. FieldReader has checked every one of them. */
final readonly class Answers
{
    /** Stored for "remove the value". Never the same as no answer or 0 (D-25). */
    public const array CLEAR = ['clear' => true];

    /** @param array<string, mixed> $values */
    public function __construct(private array $values = [], public ?int $seasonId = null) {}

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** Answered, also with "nothing". */
    public function knows(string $field): bool
    {
        return array_key_exists($field, $this->values);
    }

    /** Answered with something complete. */
    public function has(string $field): bool
    {
        $value = $this->value($field);

        return $value !== null && ! (is_array($value) && isset($value['ask']));
    }

    public function value(string $field): mixed
    {
        return $this->values[$field] ?? null;
    }

    public function with(string $field, mixed $value): self
    {
        return new self([...$this->values, $field => $value], $this->seasonId);
    }

    public function without(string ...$fields): self
    {
        return new self(array_diff_key($this->values, array_flip($fields)), $this->seasonId);
    }

    public function isCleared(string $field): bool
    {
        return $this->value($field) === self::CLEAR;
    }

    public function id(string $field): ?int
    {
        $value = $this->value($field);
        $id = is_array($value) ? $value['id'] ?? null : $value;

        return is_int($id) && $id > 0 ? $id : null;
    }

    public function int(string $field): ?int
    {
        $value = $this->value($field);

        return is_int($value) ? $value : null;
    }

    public function flag(string $field): ?bool
    {
        $value = $this->value($field);

        return is_bool($value) ? $value : null;
    }

    public function text(string $field): ?string
    {
        $value = $this->value($field);

        return is_string($value) ? $value : null;
    }

    public function money(string $field): ?Money
    {
        $piasters = $this->int($field);

        return $piasters === null ? null : Money::fromPiasters($piasters);
    }

    public function share(string $field): ?ShareFraction
    {
        $units = $this->int($field);

        return $units === null ? null : ShareFraction::fromUnits($units);
    }

    public function weight(string $field): ?WeightKg
    {
        $centiKg = $this->int($field);

        return $centiKg === null ? null : WeightKg::fromDecimalString(sprintf('%d.%02d', intdiv($centiKg, 100), $centiKg % 100));
    }

    public function date(string $field): ?CarbonImmutable
    {
        $date = $this->text($field);

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    public function method(string $field = 'method'): ?PaymentMethod
    {
        return PaymentMethod::tryFrom($this->text($field) ?? '');
    }

    public function category(string $field = 'category'): ?OutflowCategory
    {
        return OutflowCategory::tryFrom($this->text($field) ?? '');
    }

    public function customer(string $field): ?CustomerAnswer
    {
        $value = $this->value($field);

        return is_array($value) ? CustomerAnswer::fromArray($value) : null;
    }

    public function season(): ?Season
    {
        return $this->seasonId === null ? null : Season::query()->find($this->seasonId);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    public function record(string $field, string $class): ?Model
    {
        $id = $this->id($field);

        return $id === null ? null : $class::query()->find($id);
    }

    public function target(string $field): Reservation|FarmOrder|FarmInstallment|null
    {
        $value = $this->value($field);

        return is_array($value) ? self::toTarget($value) : null;
    }

    /** @return list<array{target: Reservation|FarmOrder|FarmInstallment, amount: ?Money}>|null null when it wasn't answered */
    public function lines(string $field): ?array
    {
        $value = $this->value($field);
        if (! is_array($value)) {
            return null;
        }
        $rows = [];
        foreach ($value as $row) {
            $target = self::toTarget($row);
            if ($target !== null) {
                $rows[] = ['target' => $target, 'amount' => $row['amount'] === null ? null : Money::fromPiasters($row['amount'])];
            }
        }

        return $rows;
    }

    /** @return array{reservation: int}|array{order: int}|array{installment: int} */
    public static function ofTarget(Reservation|FarmOrder|FarmInstallment $target): array
    {
        return match (true) {
            $target instanceof Reservation => ['reservation' => $target->id],
            $target instanceof FarmOrder => ['order' => $target->id],
            $target instanceof FarmInstallment => ['installment' => $target->id],
        };
    }

    /** @param array<string, mixed> $value */
    private static function toTarget(array $value): Reservation|FarmOrder|FarmInstallment|null
    {
        return match (true) {
            isset($value['reservation']) => Reservation::query()->find($value['reservation']),
            isset($value['order']) => FarmOrder::query()->find($value['order']),
            isset($value['installment']) => FarmInstallment::query()->find($value['installment']),
            default => null,
        };
    }
}
