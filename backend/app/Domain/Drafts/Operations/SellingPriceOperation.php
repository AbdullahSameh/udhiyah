<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasImpact;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Seasons\PriceChangeImpact;
use App\Domain\Seasons\SeasonGuard;
use App\Domain\Seasons\SeasonPriceField;
use App\Domain\Shared\ActorContext;

class SellingPriceOperation extends Operation implements HasImpact
{
    public function fields(Answers $a): array
    {
        $isSet = $a->season()?->price(SeasonPriceField::SellingPrice) !== null;

        return [new DraftField('price', FieldKind::Money, options: ['clearable' => $isSet]), ...($isSet ? [self::reason()] : [])];
    }

    /** The season itself changes, so nobody else may be working in it at this moment. */
    public function lock(Answers $a): void
    {
        SeasonGuard::lockOpenForUpdate(self::season($a)->id);
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->season());
    }

    public function impact(Answers $a): ?PriceChangeImpact
    {
        return $a->has('price') ? $this->tools->seasons->previewSellingPriceChange(self::season($a), $a->money('price')) : null;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->seasons->setSellingPrice($actor, self::season($a), $a->money('price'), $a->text('reason'), self::expectedVersion($draft))]);
    }
}
