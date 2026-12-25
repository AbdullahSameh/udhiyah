<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class PossibleDuplicate extends UserFacingException
{
    /** @param list<string> $references of the similar transactions */
    public function __construct(private readonly array $references)
    {
        parent::__construct('possible_duplicate');
    }

    public function errorCode(): string
    {
        return 'possible_duplicate';
    }

    public function context(): array
    {
        return ['references' => implode(', ', $this->references)];
    }
}
