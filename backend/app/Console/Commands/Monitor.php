<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Monitoring\AlertKind;
use App\Monitoring\Alerts;
use App\Monitoring\DiskSpace;
use App\Monitoring\ErrorCounter;
use App\Monitoring\HealthChecks;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramRequestFailed;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use App\Telegram\Transport\Webhook;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('app:monitor')]
#[Description('Look for technical problems and tell the person who looks after the system. Runs every minute.')]
class Monitor extends Command
{
    /** So a release or a restart is no problem yet. */
    private const int CHECKS_IN_A_ROW = 3;

    private const int WEBHOOK_EVERY_MINUTES = 5;

    private const int MAX_WAITING = 20;

    private const int RECENT_ERROR_MINUTES = 10;

    public function __construct(private readonly Alerts $alerts)
    {
        parent::__construct();
    }

    public function handle(HealthChecks $health): int
    {
        $checks = $health->run()->checks;
        $areWorkersDown = false;

        foreach ([
            function () use ($checks, &$areWorkersDown): void {
                $areWorkersDown = $this->lasts(AlertKind::Workers, $checks['workers'] === 'down');
                $this->alerts->report(AlertKind::Workers, $areWorkersDown);
            },
            // Stopped workers are the cause, and that is told already.
            fn () => $this->alerts->report(AlertKind::Telegram, $this->lasts(AlertKind::Telegram, $checks['telegram'] === 'stale' && $checks['workers'] === 'ok')),
            $this->webhook(...),
            fn () => $this->count(AlertKind::FailedUpdates, TelegramUpdate::query()->where('status', UpdateStatus::Failed)->where('received_at', '>', now()->subHour())->count()),
            // Its next attempt is noted a minute after the last one.
            fn () => $this->count(AlertKind::FailedMessages, OutboxMessage::query()->where('status', OutboxStatus::Failed)->where('next_attempt_at', '>', now()->subHour())->count()),
            fn () => $this->count(AlertKind::Errors, app(ErrorCounter::class)->recent()),
            fn () => $this->alerts->report(AlertKind::Disk, app(DiskSpace::class)->isLow()),
        ] as $check) {
            rescue($check); // the others are still made
        }

        if ($areWorkersDown) {
            // Nobody else sends the alert now.
            rescue(fn () => app()->call([new SendTelegramOutbox, 'handle']));
        }

        return self::SUCCESS;
    }

    private function count(AlertKind $kind, int $count): void
    {
        $this->alerts->report($kind, $count > 0, $count);
    }

    /** Whether it was wrong in this check and the ones before it. */
    private function lasts(AlertKind $kind, bool $isWrong): bool
    {
        $key = "monitoring:{$kind->value}";
        if (! $isWrong) {
            Cache::forget($key);

            return false;
        }
        $times = (int) Cache::get($key, 0) + 1;
        Cache::put($key, $times, now()->addMinutes(10));

        return $times >= self::CHECKS_IN_A_ROW;
    }

    private function webhook(): void
    {
        if (! app()->isProduction() || now()->minute % self::WEBHOOK_EVERY_MINUTES !== 0) {
            return;
        }
        try {
            $state = app(Webhook::class)->state();
        } catch (TelegramRequestFailed) {
            return; // it says nothing about the webhook
        }
        // An error of a minute ago is over when nothing waits any more, such as after a release.
        $fails = $state->waiting > 0 && $state->lastErrorAt?->gt(now()->subMinutes(self::RECENT_ERROR_MINUTES)) === true;
        $this->alerts->report(AlertKind::Webhook, ! $state->isOurs || $state->waiting > self::MAX_WAITING || $fails, $state->waiting);
    }
}
