<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

/** A question the user answered with "yes, save it anyway". Each is asked on its own (D-40). */
enum DraftWarning: string
{
    case PossibleDuplicate = 'possible_duplicate';
    case ReceiptAlreadyUsed = 'receipt_already_used';
}
