<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasImpact;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmPriceChangeImpact;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Shared\ActorContext;

class FarmPriceOperation extends Operation implements HasImpact
{
    public function fields(Answers $a): array
    {
        $isSet = $this->price($a)?->purchase_price_per_kg !== null;

        return [
            new DraftField('farm', FieldKind::Farm),
            new DraftField('price', FieldKind::Money, options: ['after' => ['farm'], 'clearable' => $isSet]),
            ...($isSet ? [self::reason()] : []),
        ];
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($this->price($a));
    }

    public function impact(Answers $a): ?FarmPriceChangeImpact
    {
        $farm = $a->record('farm', Farm::class);

        return $farm === null || ! $a->has('price') ? null : $this->tools->farms->previewSeasonPurchasePriceChange(self::season($a), $farm, $a->money('price'));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $farm = self::record($a, 'farm', Farm::class);
        $this->tools->farms->setSeasonPurchasePrice($actor, self::season($a), $farm, $a->money('price'), $a->text('reason'), self::expectedVersion($draft));

        return new Posted([$farm]);
    }

    private function price(Answers $a): ?FarmSeasonPrice
    {
        $farm = $a->id('farm');

        return $farm === null || $a->seasonId === null ? null : FarmSeasonPrice::forFarm($a->seasonId, $farm);
    }
}
