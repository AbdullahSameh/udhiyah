<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

/** What kind of answer a field takes. The comment is what is stored. */
enum FieldKind: string
{
    /** See CustomerAnswer */
    case Customer = 'customer';
    /** id of one of the customer's own numbers */
    case OwnPhone = 'own_phone';
    /** +201XXXXXXXXX */
    case Phone = 'phone';
    case Name = 'name';
    case Text = 'text';
    case Reason = 'reason';
    /** piasters, more than 0 */
    case Money = 'money';
    case MoneyOrZero = 'money_or_zero';
    /** hundredths of a kilogram */
    case Weight = 'weight';
    /** units of ShareFraction */
    case Share = 'share';
    case Count = 'count';
    /** Y-m-d */
    case Date = 'date';
    case Season = 'season';
    /** id, or 0 for "none" when the field allows it */
    case Reservation = 'reservation';
    case Group = 'group';
    case Member = 'member';
    case Farm = 'farm';
    /** {id} or {name} of a new one */
    case FarmOwner = 'farm_owner';
    case FarmOrder = 'farm_order';
    case Installment = 'installment';
    case Cow = 'cow';
    case Account = 'account';
    case Method = 'method';
    case Category = 'category';
    /** {reservation}, {order} or {installment}: id */
    case Target = 'target';
    /** list of targets, each with an amount or null for "what is left" */
    case Lines = 'lines';
    case Transaction = 'transaction';
    case Allocation = 'allocation';
    /** not an answer: a file of the draft */
    case File = 'file';
    case YesNo = 'yes_no';

    /** Answers that are the id of a record. */
    public function isRecord(): bool
    {
        return in_array($this, [self::OwnPhone, self::Season, self::Reservation, self::Group, self::Member, self::Farm, self::FarmOrder,
            self::Installment, self::Cow, self::Account, self::Transaction, self::Allocation], true);
    }
}
