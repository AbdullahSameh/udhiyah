<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Drafts\DraftType;
use App\Domain\Finance\PaymentMethod;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use App\Support\ShareFraction;

/** What a message says. Several phones or amounts are all kept: which one is meant is asked, never chosen. */
final readonly class MessageFacts
{
    /**
     * @param  list<string>  $phones  as written, also wrong ones
     * @param  list<Money>  $amounts
     */
    public function __construct(
        public array $phones,
        public array $amounts,
        public ?ShareFraction $share,
        public ?PaymentMethod $method,
        public ?string $name,
        public bool $saysPaid,
        public bool $saysBooked,
        /** It mentions a farm, money going back or money that was paid out. */
        public bool $isUnclear,
    ) {}

    /** Null: the kind has to be asked (A-29). */
    public function kind(): ?DraftType
    {
        return match (true) {
            $this->isUnclear || $this->phones === [] => null,
            $this->saysBooked => DraftType::Reservation,
            $this->saysPaid && $this->amounts !== [] => DraftType::CustomerPayment,
            default => null,
        };
    }

    /** More than someone to look up. */
    public function isOperation(): bool
    {
        return $this->amounts !== [] || $this->share !== null || $this->saysPaid || $this->saysBooked || $this->isUnclear;
    }

    /**
     * True when it can't be the answer to a question (A-31).
     *
     * @param  bool  $inFreeText  the question is answered with words, which may mention an amount
     */
    public function isClearlyNew(bool $inFreeText): bool
    {
        $says = $this->saysPaid || $this->saysBooked;
        if (array_any($this->phones, fn (string $phone) => PhoneNormalizer::normalize($phone)->isValid())) {
            return $inFreeText ? $says && ($this->amounts !== [] || $this->share !== null) : $says || $this->amounts !== [];
        }

        return ! $inFreeText && $this->amounts !== [] && ($says || $this->isUnclear) && $this->name !== null;
    }
}
