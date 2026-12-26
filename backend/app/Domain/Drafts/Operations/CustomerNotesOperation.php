<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class CustomerNotesOperation extends CustomerOperation
{
    public function fields(Answers $a): array
    {
        return [self::customerField(), new DraftField('notes', FieldKind::Text, false, ['volatile' => true])];
    }

    public function prefill(Answers $a): array
    {
        return ['notes' => $a->record('customer', Customer::class)?->notes];
    }

    public function lock(Answers $a): void
    {
        self::lockCustomer($a);
    }

    public function basis(Answers $a): string
    {
        return self::fingerprint([self::customer($a)->notes]);
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->customers->updateNotes($actor, self::customer($a), $a->text('notes'))]);
    }
}
