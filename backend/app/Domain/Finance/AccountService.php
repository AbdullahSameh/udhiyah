<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\Exceptions\AccountHasEarlierTransactions;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Closure;

final readonly class AccountService
{
    public const int MAX_NAME = 100;

    public function __construct(private AuditService $audit) {}

    public function create(
        ActorContext $actor,
        string $name,
        AccountKind $kind,
        Money $openingBalance,
        CarbonImmutable $openingBalanceOn,
    ): FinancialAccount {
        $actor->assertActive();
        $name = Text::required($name, 'name', self::MAX_NAME);
        $this->assertOpeningBalance($openingBalance);

        return Transactions::run(function () use ($actor, $name, $kind, $openingBalance, $openingBalanceOn): FinancialAccount {
            $account = FinancialAccount::create([
                'name' => $name,
                'kind' => $kind,
                'opening_balance' => $openingBalance,
                'opening_balance_on' => $openingBalanceOn,
            ])->refresh();
            $this->audit->record($actor, 'account.created', 'financial_account', $account->id, after: [
                'name' => $name, 'kind' => $kind->value, ...self::opening($account),
            ]);

            return $account;
        });
    }

    public function rename(ActorContext $actor, FinancialAccount $account, string $name, int $expectedVersion): FinancialAccount
    {
        $name = Text::required($name, 'name', self::MAX_NAME);

        return $this->change($actor, $account, $expectedVersion, function (FinancialAccount $account) use ($actor, $name): void {
            if ($account->name !== $name) {
                $before = $account->name;
                $account->update(['name' => $name, 'version' => $account->version + 1]);
                $this->audit->record($actor, 'account.renamed', 'financial_account', $account->id, ['name' => $before], ['name' => $name]);
            }
        });
    }

    /** Every balance of the account moves with it, so it always needs a reason (A-17). */
    public function setOpeningBalance(
        ActorContext $actor,
        FinancialAccount $account,
        Money $openingBalance,
        CarbonImmutable $on,
        string $reason,
        int $expectedVersion,
    ): FinancialAccount {
        $this->assertOpeningBalance($openingBalance);
        $reason = Reason::required($reason);

        return $this->change($actor, $account, $expectedVersion, function (FinancialAccount $account) use ($actor, $openingBalance, $on, $reason): void {
            $before = self::opening($account);
            $account->fill(['opening_balance' => $openingBalance, 'opening_balance_on' => $on]);
            if (self::opening($account) !== $before) {
                $this->assertNothingBefore($account, $on);
                $account->version++;
                $account->save();
                $this->audit->record($actor, 'account.opening_balance_set', 'financial_account', $account->id, $before, self::opening($account), $reason);
            }
        });
    }

    /** An inactive account keeps its history but takes no new money. */
    public function setActive(ActorContext $actor, FinancialAccount $account, bool $active, int $expectedVersion): FinancialAccount
    {
        return $this->change($actor, $account, $expectedVersion, function (FinancialAccount $account) use ($actor, $active): void {
            if ($account->is_active !== $active) {
                $account->update(['is_active' => $active, 'version' => $account->version + 1]);
                $this->audit->record($actor, $active ? 'account.activated' : 'account.deactivated', 'financial_account', $account->id);
            }
        });
    }

    /** @param Closure(FinancialAccount): void $change */
    private function change(ActorContext $actor, FinancialAccount $account, int $expectedVersion, Closure $change): FinancialAccount
    {
        $actor->assertActive();

        return Transactions::run(function () use ($account, $expectedVersion, $change): FinancialAccount {
            $account = FinancialAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($account->version !== $expectedVersion) {
                throw new StaleVersion;
            }
            $change($account);

            return $account->refresh();
        });
    }

    /** The opening balance already includes everything older than its date. */
    private function assertNothingBefore(FinancialAccount $account, CarbonImmutable $on): void
    {
        $exists = FinancialTransaction::query()
            ->whereAny(['account_id', 'to_account_id'], $account->id)
            ->where('occurred_on', '<', $on->toDateString())
            ->exists();
        if ($exists) {
            throw new AccountHasEarlierTransactions;
        }
    }

    private function assertOpeningBalance(Money $amount): void
    {
        if ($amount->isNegative()) {
            throw InvalidValue::money($amount->format());
        }
    }

    /** @return array{opening_balance: int, opening_balance_on: string} */
    private static function opening(FinancialAccount $account): array
    {
        return ['opening_balance' => $account->opening_balance->piasters, 'opening_balance_on' => $account->opening_balance_on->toDateString()];
    }
}
