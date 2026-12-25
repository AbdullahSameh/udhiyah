<?php

declare(strict_types=1);

namespace App\Domain\Finance;

enum TransactionType: string
{
    case CustomerPayment = 'customer_payment';
    case CustomerRefund = 'customer_refund';
    case FarmPayment = 'farm_payment';
    case OtherOutflow = 'other_outflow';
    case Transfer = 'transfer';
    case Reversal = 'reversal';
}
