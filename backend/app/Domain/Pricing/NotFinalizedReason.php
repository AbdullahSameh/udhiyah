<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

/** Why an amount can't be told yet. The order of the cases is the order in which they are shown. */
enum NotFinalizedReason: string
{
    case NotInGroup = 'not_in_group';
    case GroupHasNoCow = 'group_has_no_cow';
    case CowsMissing = 'cows_missing';
    case CowNotWeighed = 'cow_not_weighed';
    case SellingPriceNotSet = 'selling_price_not_set';
    case SlaughterFeeNotSet = 'slaughter_fee_not_set';
    case PurchasePriceNotSet = 'purchase_price_not_set';
}
