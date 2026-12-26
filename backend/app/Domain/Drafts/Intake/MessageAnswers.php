<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Drafts\DraftType;

/** What a message answers once it is known what kind of operation it is. */
final class MessageAnswers
{
    /** @return array<string, mixed> by field name, in the order they are asked */
    public static function for(DraftType $type, MessageFacts $facts): array
    {
        $customer = $facts->phones === [] && $facts->name === null ? null : ['phones' => $facts->phones, 'name' => $facts->name];
        $money = ['amount' => count($facts->amounts) === 1 ? $facts->amounts[0]->piasters : null, 'method' => $facts->method?->value];

        return array_filter(match ($type) {
            DraftType::CustomerPayment => ['payer' => $customer, ...$money],
            DraftType::Reservation => [
                'customer' => $customer,
                'share' => $facts->share?->units(),
                // An amount without a word for paying may be a price: that is asked.
                'with_payment' => $facts->saysPaid ? true : ($facts->amounts === [] ? false : null),
                ...($facts->saysPaid ? $money : []),
            ],
            DraftType::Refund => ['customer' => $facts->phones === [] ? null : ['phones' => $facts->phones], ...$money],
            DraftType::CustomerCreate => ['name' => $facts->name, 'phone' => $facts->phones[0] ?? null, 'second_phone' => $facts->phones[1] ?? null],
            DraftType::FarmPayment, DraftType::OtherOutflow, DraftType::Transfer => $money,
            default => [],
        }, fn (mixed $value) => $value !== null);
    }
}
