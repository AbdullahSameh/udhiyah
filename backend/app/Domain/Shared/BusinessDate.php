<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Money is dated by the day in Cairo, while the server's clock runs in UTC. */
final class BusinessDate
{
    public static function today(): CarbonImmutable
    {
        return self::of(CarbonImmutable::now());
    }

    public static function of(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment->toImmutable()->setTimezone(config()->string('app.display_timezone'))->toDateString());
    }
}
