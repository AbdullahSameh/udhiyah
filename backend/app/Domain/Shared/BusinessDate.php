<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use Carbon\CarbonImmutable;

/** Money is dated by the day in Cairo, while the server's clock runs in UTC. */
final class BusinessDate
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(config()->string('app.display_timezone'))->toDateString());
    }
}
