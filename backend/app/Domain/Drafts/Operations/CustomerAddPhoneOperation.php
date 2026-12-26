<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class CustomerAddPhoneOperation extends CustomerOperation
{
    public function fields(Answers $a): array
    {
        return [self::customerField(), new DraftField('phone', FieldKind::Phone, options: ['free' => true])];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->customers->addPhone($actor, self::customer($a), (string) $a->text('phone'));

        return new Posted([self::customer($a)]);
    }
}
