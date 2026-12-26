<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Customers\Exceptions\PhoneLimitReached;
use App\Domain\Drafts\Exceptions\DraftNotOpen;
use App\Domain\Drafts\Exceptions\DraftSeasonFixed;
use App\Domain\Farms\Exceptions\DuplicateCowTag;
use App\Domain\Finance\Exceptions\AccountNameTaken;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\Exceptions\AllocationsFixed;
use App\Domain\Finance\Exceptions\AlreadyReversed;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Groups\Exceptions\CowAlreadyAssigned;
use App\Domain\Groups\Exceptions\GroupAlreadyHasCow;
use App\Domain\Groups\Exceptions\GroupCapacityExceeded;
use App\Domain\Groups\Exceptions\ParticipantLimitReached;
use App\Domain\Groups\Exceptions\ReservationAlreadyGrouped;
use App\Domain\Seasons\Exceptions\SeasonYearTaken;
use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Users\Exceptions\EmailTaken;
use App\Domain\Users\Exceptions\TelegramAccountTaken;
use App\Support\Exceptions\UserFacingException;
use Illuminate\Database\QueryException;

/** Turns errors the database raises on purpose into messages a user can act on. */
final class DatabaseErrorMapper
{
    private const string UNIQUE_VIOLATION = '23505';

    /** @var array<array-key, class-string<UserFacingException>> by SQLSTATE */
    private const array STATES = [
        '55P03' => ConcurrentModification::class, // lock timeout
        '40001' => ConcurrentModification::class, // serialization failure
        '40P01' => ConcurrentModification::class, // deadlock
        'UD010' => ParticipantLimitReached::class,
        'UD011' => GroupCapacityExceeded::class,
        'UD001' => PhoneLimitReached::class,
        'UD030' => AllocationExceedsPayment::class,
        'UD031' => InvalidAllocationTarget::class,
        'UD033' => AllocationsFixed::class,
        'UD040' => DraftNotOpen::class,
        'UD041' => DraftSeasonFixed::class,
    ];

    /** @var array<string, class-string<UserFacingException>> by the name of a unique constraint or index */
    private const array UNIQUE = [
        'seasons_year_unique' => SeasonYearTaken::class,
        'customer_phones_phone_e164_unique' => PhoneAlreadyRegistered::class,
        'customer_phones_one_primary' => ConcurrentModification::class,
        'cows_season_farm_tag_unique' => DuplicateCowTag::class,
        'group_members_one_active_per_reservation' => ReservationAlreadyGrouped::class,
        'group_cow_assignments_active_cow_unique' => CowAlreadyAssigned::class,
        'group_cow_assignments_active_group_unique' => GroupAlreadyHasCow::class,
        'seasons_single_current' => ConcurrentModification::class,
        'financial_accounts_name_unique' => AccountNameTaken::class,
        'financial_transactions_reverses_tx_id_unique' => AlreadyReversed::class,
        'users_email_unique' => EmailTaken::class,
        'telegram_links_user_id_unique' => TelegramAccountTaken::class,
        'telegram_links_telegram_user_id_unique' => TelegramAccountTaken::class,
        'telegram_link_codes_user_id_unique' => ConcurrentModification::class,
        'financial_transactions_idempotency_key_unique' => OperationKeyReused::class,
    ];

    public static function map(QueryException $e): ?UserFacingException
    {
        $state = $e->errorInfo[0] ?? '';
        $class = $state === self::UNIQUE_VIOLATION
            ? self::UNIQUE[self::constraintName($e)] ?? null
            : self::STATES[$state] ?? null;

        return $class === null ? null : new $class(previous: $e);
    }

    /** PostgreSQL names the constraint in quotes on the first line of its message. */
    private static function constraintName(QueryException $e): string
    {
        $firstLine = strtok((string) ($e->errorInfo[2] ?? ''), "\n");

        return preg_match('/"([^"]+)"\s*$/', (string) $firstLine, $m) === 1 ? $m[1] : '';
    }
}
