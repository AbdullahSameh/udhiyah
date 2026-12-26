<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class CustomerCreateOperation extends CustomerOperation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('name', FieldKind::Name),
            new DraftField('phone', FieldKind::Phone, options: ['free' => true]),
            new DraftField('second_phone', FieldKind::Phone, false, ['free' => true]),
            self::notes(),
        ];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $phones = array_values(array_filter([$a->text('phone'), $a->text('second_phone')]));

        return new Posted([$this->tools->customers->create($actor, (string) $a->text('name'), $phones, $a->text('notes'))]);
    }
}
