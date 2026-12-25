<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Text;
use Carbon\CarbonImmutable;

/** How much moved, through which account, how and when. */
final readonly class Movement
{
    public const int MAX_EXTERNAL_REF = 100;

    public function __construct(
        public Money $amount,
        public FinancialAccount $account,
        /** Null only for a transfer between accounts. */
        public ?PaymentMethod $method,
        public CarbonImmutable $occurredOn,
        public ?string $externalRef = null,
    ) {}

    /** @return array<string, mixed> */
    public function columns(bool $methodRequired = true): array
    {
        if ($this->amount->isZero() || $this->amount->isNegative()) {
            throw InvalidValue::money($this->amount->format());
        }
        if ($methodRequired && $this->method === null) {
            throw InvalidValue::blank('method');
        }

        return [
            'amount' => $this->amount,
            'account_id' => $this->account->id,
            'method' => $this->method,
            'occurred_on' => $this->occurredOn,
            'external_ref' => Text::optional($this->externalRef, 'external_ref', self::MAX_EXTERNAL_REF),
        ];
    }
}
