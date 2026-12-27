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
    /** 100 EGP. A smaller number in talk is an hour or a count. */
    public const int LEAST_IN_GROUP = 10_000;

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
        public bool $isQuestion = false,
        /** With a share it is a booking: a cow is mentioned, someone wants it, or there is only a name besides. */
        public bool $mentionsCow = false,
        /** An amount that was only partly understood, such as "خمسة آلاف". */
        public bool $hasUnreadAmount = false,
        /** A number that starts like a phone number and is too short for one. */
        public bool $hasShortPhone = false,
    ) {}

    /** What it is in the team group, where people also just talk (A-40, A-55). */
    public function inGroup(): MessageKind
    {
        return match (true) {
            $this->isQuestion && $this->phones === [] => MessageKind::Talk,
            $this->isClearlyNew(false) => MessageKind::Recognized,
            $this->isQuestion => MessageKind::Talk,
            $this->isMoreThanAnAmount(), $this->mayBeAnAmount() => MessageKind::Unclear,
            default => MessageKind::Talk,
        };
    }

    /** What the words say, also when the rest is missing. Null: it has to be asked. */
    public function kindInGroup(): ?DraftType
    {
        return match (true) {
            $this->isUnclear => null,
            $this->saysBooked => DraftType::Reservation,
            $this->saysPaid => DraftType::CustomerPayment,
            $this->share !== null && $this->mentionsCow => DraftType::Reservation,
            default => null,
        };
    }

    /** False when it can only be an operation because it mentions an amount: "5000 كتير أوي" too. */
    public function isMoreThanAnAmount(): bool
    {
        return $this->saysPaid || $this->saysBooked || $this->phones !== [] || $this->hasShortPhone || ($this->share !== null && $this->mentionsCow);
    }

    private function mayBeAnAmount(): bool
    {
        $hasAmount = $this->hasUnreadAmount || array_any($this->amounts, fn (Money $m) => $m->piasters >= self::LEAST_IN_GROUP);

        return $hasAmount && ($this->name !== null || $this->method !== null || $this->isUnclear);
    }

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
