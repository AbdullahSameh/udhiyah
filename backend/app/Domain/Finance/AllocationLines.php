<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Reservations\Reservation;
use App\Support\Money;

final class AllocationLines
{
    /**
     * The lines of a payment. One without an amount takes what the others leave of it.
     *
     * @param  list<array{target: Reservation|FarmOrder|FarmInstallment, amount: ?Money}>  $rows
     * @return list<AllocationLine>
     */
    public static function resolve(Money $amount, array $rows): array
    {
        $rest = $amount->minus(Money::sum(array_filter(array_column($rows, 'amount'))));
        $lines = [];
        foreach ($rows as ['target' => $target, 'amount' => $typed]) {
            if ($typed === null && ($rest->isZero() || $rest->isNegative())) {
                throw new AllocationExceedsPayment;
            }
            $lines[] = new AllocationLine($target, $typed ?? $rest);
            $rest = $typed === null ? Money::zero() : $rest;
        }

        return $lines;
    }
}
