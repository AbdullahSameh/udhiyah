<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\InvalidValue;
use Stringable;

/** A share of one cow: at least 1/7, at most 1, with a reduced denominator of 1 to 7 (D-01). */
final readonly class ShareFraction implements Stringable
{
    /** The least common multiple of 1..7, so every valid share is a whole number of units. */
    public const int TOTAL_UNITS = 420;

    public const int MIN_UNITS = 60;

    private const int MAX_DENOMINATOR = 7;

    private function __construct(public int $numerator, public int $denominator) {}

    public static function of(int $numerator, int $denominator): self
    {
        if ($numerator < 1 || $denominator < 1 || $numerator > $denominator) {
            throw InvalidValue::share("{$numerator}/{$denominator}");
        }

        $gcd = self::gcd($numerator, $denominator);
        $share = new self(intdiv($numerator, $gcd), intdiv($denominator, $gcd));

        if ($share->denominator > self::MAX_DENOMINATOR || $share->units() < self::MIN_UNITS) {
            throw InvalidValue::share("{$numerator}/{$denominator}");
        }

        return $share;
    }

    public static function parse(string $input): self
    {
        if (preg_match('/^(\d{1,3})(?:\s*\/\s*(\d{1,3}))?$/D', Digits::fromInput($input), $m) !== 1) {
            throw InvalidValue::share($input);
        }

        return self::of((int) $m[1], (int) ($m[2] ?? 1));
    }

    public static function fromUnits(int $units): self
    {
        return self::of($units, self::TOTAL_UNITS);
    }

    /** @return list<self> largest first */
    public static function allValid(): array
    {
        $byUnits = [];

        for ($d = 1; $d <= self::MAX_DENOMINATOR; $d++) {
            for ($n = 1; $n <= $d; $n++) {
                $share = self::of($n, $d);
                $byUnits[$share->units()] = $share;
            }
        }

        krsort($byUnits);

        return array_values($byUnits);
    }

    public function units(): int
    {
        return intdiv($this->numerator * self::TOTAL_UNITS, $this->denominator);
    }

    public function equals(self $other): bool
    {
        return $this->units() === $other->units();
    }

    public function __toString(): string
    {
        return "{$this->numerator}/{$this->denominator}";
    }

    private static function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : self::gcd($b, $a % $b);
    }
}
