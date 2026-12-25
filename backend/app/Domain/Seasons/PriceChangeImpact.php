<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Domain\Pricing\ReservationChargeDelta;

/** What a new selling price or slaughtering fee does to every active reservation of the season. */
final readonly class PriceChangeImpact
{
    /** @param list<ReservationChargeDelta> $rows by reservation id */
    public function __construct(public array $rows) {}

    /** @return list<ReservationChargeDelta> */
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
