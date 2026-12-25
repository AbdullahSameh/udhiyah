<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\InvalidValue;

/** An exact EGP amount in piasters (1 EGP = 100 piasters). */
final readonly class Money
{
    /** Larger amounts could overflow the integer math in Pricing. */
    private const int MAX_EGP_DIGITS = 9;

    private function __construct(public int $piasters) {}

    public static function fromPiasters(int $piasters): self
    {
        return new self($piasters);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function parsePositive(string $input): self
    {
        $money = self::parseNonNegative($input);

        return $money->isZero() ? throw InvalidValue::money($input) : $money;
    }

    /** Accepts 0. An empty string is invalid, never 0. */
    public static function parseNonNegative(string $input): self
    {
        $s = Digits::fromInput($input);

        if (preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/D', $s, $m) !== 1) {
            throw InvalidValue::money($input);
        }

        $egp = ltrim(str_replace(',', '', $m[1]), '0');

        if (strlen($egp) > self::MAX_EGP_DIGITS) {
            throw InvalidValue::money($input);
        }

        return new self((int) $egp * 100 + (int) str_pad($m[2] ?? '', 2, '0'));
    }

    public function plus(self $other): self
    {
        return new self($this->piasters + $other->piasters);
    }

    public function minus(self $other): self
    {
        return new self($this->piasters - $other->piasters);
    }

    public function negated(): self
    {
        return new self(-$this->piasters);
    }

    /** Itself, or 0 when it is negative. */
    public function positivePart(): self
    {
        return new self(max($this->piasters, 0));
    }

    /** @param iterable<self> $amounts */
    public static function sum(iterable $amounts): self
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount->piasters;
        }

        return new self($total);
    }

    public function isZero(): bool
    {
        return $this->piasters === 0;
    }

    public function isNegative(): bool
    {
        return $this->piasters < 0;
    }

    public function equals(self $other): bool
    {
        return $this->piasters === $other->piasters;
    }

    public function exceeds(self $other): bool
    {
        return $this->piasters > $other->piasters;
    }

    /** "22,500", "19.50", "-100": piasters are shown only when there are any. */
    public function format(): string
    {
        $abs = abs($this->piasters);
        $egp = strrev(implode(',', str_split(strrev((string) intdiv($abs, 100)), 3)));
        $rest = $abs % 100;

        return ($this->isNegative() ? '-' : '').$egp.($rest === 0 ? '' : sprintf('.%02d', $rest));
    }
}
