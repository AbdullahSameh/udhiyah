<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class CustomerRenameOperation extends CustomerOperation
{
    public function fields(Answers $a): array
    {
        return [self::customerField(), new DraftField('name', FieldKind::Name), self::reason()];
    }

    public function lock(Answers $a): void
    {
        self::lockCustomer($a);
    }

    public function basis(Answers $a): string
    {
        return self::fingerprint([self::customer($a)->name]);
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->customers->rename($actor, self::customer($a), (string) $a->text('name'), (string) $a->text('reason'))]);
    }
}
