<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;

class CowTagOperation extends Operation
{
    public function fields(Answers $a): array
    {
        $hasTag = $a->record('cow', Cow::class)?->tag !== null;

        return [
            new DraftField('cow', FieldKind::Cow),
            new DraftField('tag', FieldKind::Text, options: ['max' => FarmService::MAX_TAG, 'clearable' => $hasTag]),
            ...($hasTag ? [self::reason()] : []),
        ];
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('cow', Cow::class));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->setCowTag($actor, self::record($a, 'cow', Cow::class), $a->text('tag'), $a->text('reason'), self::expectedVersion($draft))]);
    }
}
