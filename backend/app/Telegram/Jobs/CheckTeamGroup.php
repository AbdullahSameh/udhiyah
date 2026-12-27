<?php

declare(strict_types=1);

namespace App\Telegram\Jobs;

use App\Telegram\Group\TeamGroupCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Right after a group was linked. Otherwise the schedule checks it. */
class CheckTeamGroup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(TeamGroupCheck $check): void
    {
        $check->run();
    }
}
