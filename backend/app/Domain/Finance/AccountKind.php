<?php

declare(strict_types=1);

namespace App\Domain\Finance;

enum AccountKind: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case Wallet = 'wallet';
    case Other = 'other';
}
