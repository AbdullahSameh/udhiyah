<?php

declare(strict_types=1);

namespace App\Http\Controllers\Health;

use App\Console\Commands\Heartbeat;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** Without the database nothing works (503). Without Redis or the scheduler the panel still does. */
class CoreHealthController extends Controller
{
    private const int STALE_AFTER_MINUTES = 5;

    public function __invoke(): JsonResponse
    {
        $database = $this->answers(fn () => DB::select('select 1'));

        $checks = [
            'database' => $database ? 'ok' : 'down',
            'redis' => $this->answers(fn () => Redis::connection('health')->ping()) ? 'ok' : 'down',
            'scheduler' => $database ? $this->scheduler() : 'unknown',
        ];

        $status = match (true) {
            ! $database => 'down',
            array_unique(array_values($checks)) === ['ok'] => 'ok',
            default => 'degraded',
        };

        return response()->json(['status' => $status, 'checks' => $checks], $database ? 200 : 503);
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

    private function scheduler(): string
    {
        $beatAt = DB::table('system_heartbeats')->where('name', Heartbeat::SCHEDULER)->value('beat_at');

        return $beatAt !== null && Carbon::parse($beatAt)->gte(now()->subMinutes(self::STALE_AFTER_MINUTES)) ? 'ok' : 'stale';
    }
}
