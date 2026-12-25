<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Domain\Shared\Exceptions\SeasonClosed;

/** Every change to a season's data takes one of these locks first, so a season can't close in the middle of it. */
final class SeasonGuard
{
    /** For changing something inside the season. */
    public static function lockOpen(int $seasonId): Season
    {
        return self::assertOpen(Season::query()->sharedLock()->findOrFail($seasonId));
    }

    /** For changing the season itself. */
    public static function lockOpenForUpdate(int $seasonId): Season
    {
        return self::assertOpen(Season::query()->lockForUpdate()->findOrFail($seasonId));
    }

    private static function assertOpen(Season $season): Season
    {
        return $season->isOpen() ? $season : throw new SeasonClosed;
    }
}
