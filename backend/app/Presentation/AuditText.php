<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\Channel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use UnhandledMatchError;

/** One entry of the audit log in words, for the panel. An action this version doesn't know shows its own name. */
final class AuditText
{
    /** Secrets, numbers of Telegram and lists that say nothing to a person. */
    private const array HIDDEN = ['code_hash', 'code_expires_at', 'chat_id', 'telegram_user_id', 'allocations', 'impact'];

    public static function title(string $action): string
    {
        try {
            return match ($action) {
                'draft.posted' => __('Operation saved'),
                'draft.cancelled' => __('Unfinished operation cancelled'),
                'draft.discarded' => __('Photo taken off an operation'),
                'team_group.linked' => __('Team group linked'),
                'team_group.unlinked' => __('Team group unlinked'),
                'telegram.refused' => __('A stranger wrote to the bot'),
                default => OperationNotice::title($action),
            };
        } catch (UnhandledMatchError) {
            return $action;
        }
    }

    public static function kind(string $entity): string
    {
        return match ($entity) {
            'financial_transaction' => __('Transaction'),
            'reservation' => __('Reservation'),
            'customer' => __('Customer'),
            'group' => __('Group'),
            'cow' => __('Cow'),
            'farm' => __('Farm'),
            'farm_owner' => __('Farm owner'),
            'farm_order' => __('Farm order'),
            'farm_installment' => __('Installment'),
            'farm_season_price' => __('Farm price'),
            'season' => __('Season'),
            'financial_account' => __('Account'),
            'user' => __('User'),
            'team_group' => __('Team group'),
            'operation_draft' => __('Operation'),
            'telegram_user' => __('Telegram account'),
            default => $entity,
        };
    }

    public static function channel(string $channel): string
    {
        return match (Channel::from($channel)) {
            Channel::Telegram => __('Telegram bot'),
            Channel::Panel => __('Control panel'),
            Channel::System => __('The system'),
        };
    }

    public static function who(AuditLog $entry): string
    {
        return ($entry->actor_user_id === null ? null : User::query()->find($entry->actor_user_id)?->name) ?? __('The system');
    }

    /**
     * What it was and what it became. A corrected transaction is compared with the one that replaced it.
     *
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    public static function comparison(AuditLog $entry, ?Model $record): array
    {
        if ($entry->action === 'transaction.corrected' && $record instanceof FinancialTransaction && $record->correctedBy !== null) {
            return self::rows(OperationNotice::facts($record), OperationNotice::facts($record->correctedBy));
        }

        if ($record instanceof FinancialTransaction && str_ends_with($entry->action, '.posted')) {
            return self::rows([], OperationNotice::facts($record)); // a transaction never changes
        }

        return self::rows(self::shown($entry->before), self::shown($entry->after));
    }

    /**
     * @param  array<string, string|null>  $before
     * @param  array<string, string|null>  $after
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    private static function rows(array $before, array $after): array
    {
        $labels = array_keys($before + $after);

        return array_values(array_filter(
            array_map(fn (string $label) => ['label' => $label, 'before' => $before[$label] ?? null, 'after' => $after[$label] ?? null], $labels),
            fn (array $row) => $row['before'] !== null || $row['after'] !== null,
        ));
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, string|null> by label
     */
    private static function shown(?array $values): array
    {
        $shown = [];
        foreach ($values ?? [] as $key => $value) {
            if (! in_array($key, self::HIDDEN, true) && preg_match('/_ids?$/', $key) !== 1) {
                $shown[OperationNotice::field($key) ?? $key] = OperationNotice::value($key, $value) ?? self::plain($value);
            }
        }
        foreach (OperationNotice::namedRecords($values) as $kind => $name) {
            $shown[str_starts_with($kind, 'to_') ? __('To') : self::kind($kind)] = $name;
        }

        return $shown;
    }

    private static function plain(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_scalar($value) => (string) $value,
            is_array($value) && array_is_list($value) && array_all($value, fn (mixed $item) => is_string($item)) => implode(__(', '), $value),
            default => null,
        };
    }
}
