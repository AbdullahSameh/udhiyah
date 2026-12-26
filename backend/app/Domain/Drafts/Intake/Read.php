<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Drafts\OperationDraft;
use App\Support\Exceptions\UserFacingException;

/** An operation made from a message, and what in the message couldn't be used. */
final readonly class Read
{
    /** @param list<UserFacingException> $problems */
    public function __construct(public OperationDraft $draft, public array $problems) {}
}
