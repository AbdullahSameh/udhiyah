<?php

declare(strict_types=1);

namespace App\Domain\Finance;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case InstaPay = 'instapay';
    case VodafoneCash = 'vodafone_cash';
    case OtherWallet = 'other_wallet';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';
}
