<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('app:heartbeat')]
#[Description('Record that the scheduler is alive. /health/core reports it as stale after 5 minutes.')]
class Heartbeat extends Command
{
    public const string SCHEDULER = 'scheduler';

    public function handle(): int
    {
        DB::table('system_heartbeats')->upsert(['name' => self::SCHEDULER, 'beat_at' => now()], ['name'], ['beat_at']);

        return self::SUCCESS;
    }
}
