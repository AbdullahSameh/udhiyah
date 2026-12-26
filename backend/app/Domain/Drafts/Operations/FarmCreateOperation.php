<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\FarmOwner;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;

class FarmCreateOperation extends Operation
{
    public function usesSeason(): bool
    {
        return false;
    }

    public function fields(Answers $a): array
    {
        return [
            new DraftField('name', FieldKind::Name, options: ['max' => FarmService::MAX_NAME]),
            new DraftField('owner', FieldKind::FarmOwner),
            ...($a->id('owner') === null ? [new DraftField('owner_phone', FieldKind::Text, false, ['max' => FarmService::MAX_OWNER_PHONE])] : []),
            new DraftField('location', FieldKind::Text, false, ['max' => FarmService::MAX_LOCATION]),
        ];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $new = $a->value('owner');
        $owner = $a->record('owner', FarmOwner::class)
            ?? $this->tools->farms->createOwner($actor, (string) (is_array($new) ? $new['name'] ?? '' : ''), $a->text('owner_phone'));

        return new Posted([$this->tools->farms->createFarm($actor, $owner, (string) $a->text('name'), $a->text('location'))]);
    }
}
