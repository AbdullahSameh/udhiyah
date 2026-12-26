<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasImpact;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Cow;
use App\Domain\Farms\WeightChangeImpact;
use App\Domain\Shared\ActorContext;

class CowWeightOperation extends Operation implements HasImpact
{
    public function fields(Answers $a): array
    {
        $isWeighed = $a->record('cow', Cow::class)?->weight_kg !== null;

        return [
            new DraftField('cow', FieldKind::Cow),
            new DraftField('weight', FieldKind::Weight, options: ['clearable' => $isWeighed]),
            ...($isWeighed ? [self::reason()] : []),
        ];
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('cow', Cow::class));
    }

    public function impact(Answers $a): ?WeightChangeImpact
    {
        $cow = $a->record('cow', Cow::class);

        return $cow === null || ! $a->has('weight') ? null : $this->tools->farms->previewWeightChange($cow, $a->weight('weight'));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->recordWeight($actor, self::record($a, 'cow', Cow::class), $a->weight('weight'), $a->text('reason'), self::expectedVersion($draft))]);
    }
}
