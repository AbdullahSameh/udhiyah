<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Support\Money;
use InvalidArgumentException;

/** An exact amount, or the reasons why there is none yet. Never 0 or an estimate in place of an unknown (BD-02). */
final readonly class ChargeResult
{
    /** @param list<NotFinalizedReason> $reasons */
    private function __construct(public ?Money $amount, public array $reasons) {}

    public static function finalized(Money $amount): self
    {
        return new self($amount, []);
    }

    public static function notFinalized(NotFinalizedReason ...$reasons): self
    {
        if ($reasons === []) {
            throw new InvalidArgumentException('An amount that is not final needs a reason.');
        }

        return new self(null, array_values(array_filter(NotFinalizedReason::cases(), fn ($case) => in_array($case, $reasons, true))));
    }

    /** @phpstan-assert-if-true !null $this->amount */
    public function isFinalized(): bool
    {
        return $this->amount !== null;
    }

    /** @return array{amount: ?int, reasons: list<string>} */
    public function toArray(): array
    {
        return ['amount' => $this->amount?->piasters, 'reasons' => array_map(fn ($reason) => $reason->value, $this->reasons)];
    }
}
