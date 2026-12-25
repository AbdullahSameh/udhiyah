<?php

declare(strict_types=1);

namespace App\Domain\Farms;

/** What a new farm price does to every order of that farm in the season. Customers are never affected. */
final readonly class FarmPriceChangeImpact
{
    /** @param list<FarmOrderPayableDelta> $rows by order id */
    public function __construct(public array $rows) {}

    /** @return list<FarmOrderPayableDelta> */
    public function affected(): array
    {
        return array_values(array_filter($this->rows, fn ($row) => $row->isAffected()));
    }

    public function affectedCount(): int
    {
        return count($this->affected());
    }

    /** @return array{affected: int, rows: list<array<string, mixed>>} what the history keeps: only the rows that change */
    public function toArray(): array
    {
        return ['affected' => $this->affectedCount(), 'rows' => array_map(fn ($row) => $row->toArray(), $this->affected())];
    }
}
