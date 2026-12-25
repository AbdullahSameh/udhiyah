<?php

declare(strict_types=1);

use App\Domain\Seasons\Exceptions\SeasonYearTaken;
use App\Domain\Shared\DatabaseErrorMapper;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('maps lock timeouts, serialization failures and deadlocks', fn (string $s) => expect(DatabaseErrorMapper::map(queryException($s)))->toBeInstanceOf(ConcurrentModification::class))
    ->with(['55P03', '40001', '40P01']);
it('ignores unknown states', fn () => expect(DatabaseErrorMapper::map(queryException('42P01')))->toBeNull());
it('maps a violated constraint by its exact name', function () {
    $violation = fn (string $state, string $constraint) => queryException($state, "ERROR:  duplicate key value violates unique constraint \"{$constraint}\"\nDETAIL:  Key (year)=(2027) already exists.");
    expect(DatabaseErrorMapper::map($violation('23505', 'seasons_year_unique')))->toBeInstanceOf(SeasonYearTaken::class)
        ->and(DatabaseErrorMapper::map($violation('23505', 'seasons_year_unique_old')))->toBeNull()
        ->and(DatabaseErrorMapper::map($violation('23514', 'seasons_year_unique')))->toBeNull();
});
