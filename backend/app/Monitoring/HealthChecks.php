<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Console\Commands\Heartbeat;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupStatus;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/** What works right now. Without the database nothing does. Without Redis, the scheduler or the bot the panel still does. */
class HealthChecks
{
    private const int STALE_AFTER_MINUTES = 5;

    public function run(): HealthReport
    {
        $database = $this->answers(fn () => DB::select('select 1'));
        $redis = $this->answers(fn () => Redis::connection('health')->ping());

        $checks = [
            'database' => $database ? 'ok' : 'down',
            'redis' => $redis ? 'ok' : 'down',
            'scheduler' => $database ? $this->scheduler() : 'unknown',
            'telegram' => $database ? $this->telegram() : 'unknown',
            'workers' => $redis ? $this->workers() : 'unknown',
        ];

        return new HealthReport(match (true) {
            ! $database => 'down',
            array_unique(array_values($checks)) === ['ok'] => 'ok',
            default => 'degraded',
        }, $checks);
    }

    private function answers(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Messages nobody handled, or answers that don't get out. */
    private function telegram(): string
    {
        $since = now()->subMinutes(self::STALE_AFTER_MINUTES);
        $isLate = TelegramUpdate::query()->where('status', UpdateStatus::Received)->where('received_at', '<', $since)->exists()
            || OutboxMessage::query()->sendable()->where('created_at', '<', $since)
                // The bot was removed from it, and the user who linked it knows.
                ->whereNotIn('chat_id', TeamGroup::query()->where('status', TeamGroupStatus::Unreachable)->select('chat_id'))->exists();

        return $isLate ? 'stale' : 'ok';
    }

    private function scheduler(): string
    {
        $beatAt = DB::table('system_heartbeats')->where('name', Heartbeat::SCHEDULER)->value('beat_at');

        return $beatAt !== null && Carbon::parse($beatAt)->gte(now()->subMinutes(self::STALE_AFTER_MINUTES)) ? 'ok' : 'stale';
    }

    private function workers(): string
    {
        try {
            return app(MasterSupervisorRepository::class)->all() === [] ? 'down' : 'ok';
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
