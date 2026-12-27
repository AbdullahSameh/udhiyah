<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\Group\TeamGroupCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:check-group')]
#[Description('Check that only users of the system are in the team group and that the bot can work there. Runs every 5 minutes.')]
class TeamGroupCheckCommand extends Command
{
    public function handle(TeamGroupCheck $check): int
    {
        $check->run();

        return self::SUCCESS;
    }
}
