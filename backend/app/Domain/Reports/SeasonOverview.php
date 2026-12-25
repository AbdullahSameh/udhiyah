<?php

declare(strict_types=1);

namespace App\Domain\Reports;

/** How many reservations, groups and cows a season has. */
final readonly class SeasonOverview
{
    /** @param list<FarmCows> $farms by name */
    public function __construct(
        public int $activeReservations,
        public int $cancelledReservations,
        /** Active reservations that are in no group yet. */
        public int $withoutGroup,
        /** Booked by active reservations, in 420ths of a cow. */
        public int $bookedUnits,
        public int $fullGroups,
        public int $groupsWithRoom,
        /** Groups that have members but no cow. */
        public int $groupsWaitingForCow,
        public array $farms,
    ) {}
}
