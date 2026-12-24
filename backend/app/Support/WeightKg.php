<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\InvalidValue;

/** An exact cow weight in hundredths of a kilogram, from 0.01 to 2,000 kg (A-1). */
final readonly class WeightKg
{
    public const int MAX_CENTI_KG = 200_000;

    private function __construct(public int $centiKg) {}

    public static function parse(string $input): self
    {
        if (preg_match('/^(\d{1,4})(?:\.(\d{1,2}))?$/D', Digits::fromInput($input), $m) !== 1) {
            throw InvalidValue::weight($input);
        }

        $centiKg = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        if ($centiKg < 1 || $centiKg > self::MAX_CENTI_KG) {
            throw InvalidValue::weight($input);
        }

        return new self($centiKg);
    }

    /** Reads a NUMERIC(8,2) value as the database returns it. */
    public static function fromDecimalString(string $value): self
    {
        return self::parse($value);
    }

    public function toDecimalString(): string
    {
        return sprintf('%d.%02d', intdiv($this->centiKg, 100), $this->centiKg % 100);
    }
}
