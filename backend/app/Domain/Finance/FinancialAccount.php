<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Where money is kept: a cash box, a bank account or a wallet. Its balance is always derived (D-08).
 *
 * @property int $id
 * @property string $name
 * @property AccountKind $kind
 * @property string $currency
 * @property Money $opening_balance
 * @property CarbonImmutable $opening_balance_on no transaction of the account is older than this (A-17)
 * @property bool $is_active
 * @property int $version
 */
#[Unguarded]
class FinancialAccount extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => AccountKind::class,
            'opening_balance' => MoneyCast::class,
            'opening_balance_on' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }
}
