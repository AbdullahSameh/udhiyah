<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Farms\FarmPriceChangeImpact;
use App\Domain\Farms\WeightChangeImpact;
use App\Domain\Seasons\PriceChangeImpact;

/** An operation that changes what other people owe, which is shown before it is saved (D-06). */
interface HasImpact
{
    /** Null while the new value isn't known. */
    public function impact(Answers $answers): PriceChangeImpact|FarmPriceChangeImpact|WeightChangeImpact|null;
}
