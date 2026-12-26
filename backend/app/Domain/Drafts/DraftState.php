<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

enum DraftState: string
{
    /** Something is missing. */
    case Pending = 'pending';
    /** Complete, waiting for someone to confirm it. */
    case NeedsReview = 'needs_review';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Pending, self::NeedsReview];
    }
}
