<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Customers\CustomerPhone;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class CustomerReleasePhoneOperation extends CustomerOperation
{
    public function fields(Answers $a): array
    {
        return [self::customerField(), new DraftField('phone', FieldKind::OwnPhone, options: ['after' => ['customer'], 'customer' => $a->id('customer')]), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->customers->releasePhone($actor, self::record($a, 'phone', CustomerPhone::class), (string) $a->text('reason'));

        return new Posted([self::customer($a)]);
    }
}
