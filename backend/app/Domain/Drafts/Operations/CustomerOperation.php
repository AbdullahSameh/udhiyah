<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;

/** A customer belongs to no season, so a closed one never stops these. */
abstract class CustomerOperation extends Operation
{
    public function usesSeason(): bool
    {
        return false;
    }

    protected static function customerField(): DraftField
    {
        return new DraftField('customer', FieldKind::Customer, options: ['existing' => true]);
    }

    protected static function customer(Answers $a): Customer
    {
        return self::record($a, 'customer', Customer::class);
    }

    protected static function lockCustomer(Answers $a): void
    {
        self::lockRow($a->record('customer', Customer::class));
    }
}
