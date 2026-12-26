<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftOperation;
use App\Domain\Drafts\Exceptions\DraftIncomplete;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\OperationTools;
use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonGuard;
use App\Domain\Shared\BusinessDate;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** What most operations have in common. */
abstract class Operation implements DraftOperation
{
    /** Answers that are a record of one season. */
    private const array SEASONAL = [
        'reservation' => Reservation::class, 'group' => CowGroup::class, 'order' => FarmOrder::class, 'installment' => FarmInstallment::class,
        'cow' => Cow::class, 'transaction' => FinancialTransaction::class, 'allocation' => PaymentAllocation::class,
    ];

    public function __construct(protected readonly OperationTools $tools) {}

    /** Money moves today unless someone says otherwise, and through the only account there is. */
    public function prefill(Answers $a): array
    {
        $accounts = FinancialAccount::query()->where('is_active', true)->limit(2)->pluck('id');

        return ['date' => BusinessDate::today()->toDateString(), ...($accounts->count() === 1 ? ['account' => $accounts[0]] : [])];
    }

    public function usesSeason(): bool
    {
        return true;
    }

    public function seasonOf(Answers $a): ?int
    {
        foreach (self::SEASONAL as $field => $class) {
            $record = $a->record($field, $class);
            if ($record !== null) {
                return $record->getAttribute('season_id');
            }
        }

        return ($a->lines('lines')[0]['target'] ?? null)?->season_id;
    }

    public function lock(Answers $a): void
    {
        if ($a->seasonId !== null) {
            SeasonGuard::lockOpen($a->seasonId);
        }
    }

    public function basis(Answers $a): ?string
    {
        return null;
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return false;
    }

    /** @return list<DraftField> */
    protected static function movementFields(): array
    {
        return [new DraftField('amount', FieldKind::Money), new DraftField('method', FieldKind::Method), new DraftField('account', FieldKind::Account)];
    }

    /** @return list<DraftField> */
    protected static function movementDetails(): array
    {
        return [new DraftField('date', FieldKind::Date, false), new DraftField('external_ref', FieldKind::Text, false, ['max' => Movement::MAX_EXTERNAL_REF])];
    }

    protected static function reason(): DraftField
    {
        return new DraftField('reason', FieldKind::Reason);
    }

    protected static function notes(): DraftField
    {
        return new DraftField('notes', FieldKind::Text, false);
    }

    protected static function movement(Answers $a): Movement
    {
        return new Movement(
            self::need($a->money('amount')),
            self::need($a->record('account', FinancialAccount::class)),
            $a->method(),
            $a->date('date') ?? BusinessDate::today(),
            $a->text('external_ref'),
        );
    }

    protected static function season(Answers $a): Season
    {
        return self::need($a->season());
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected static function record(Answers $a, string $field, string $class): Model
    {
        return self::need($a->record($field, $class));
    }

    /**
     * @template T
     *
     * @param  T|null  $value
     * @return T
     */
    protected static function need(mixed $value): mixed
    {
        return $value ?? throw new DraftIncomplete;
    }

    /** The card shows a record as it was in this version. */
    protected static function versionOf(?Model $record): ?string
    {
        return $record === null ? null : 'v'.$record->getAttribute('version');
    }

    /** What a service must still find: the version the card was based on. */
    protected static function expectedVersion(OperationDraft $draft): int
    {
        return (int) substr((string) $draft->basis, 1);
    }

    protected static function lockRow(?Model $record): void
    {
        if ($record !== null) {
            $record::query()->whereKey($record->getKey())->lockForUpdate()->first();
        }
    }

    /** @param array<array-key, mixed> $facts */
    protected static function fingerprint(array $facts): string
    {
        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }
}
