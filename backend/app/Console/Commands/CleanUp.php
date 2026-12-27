<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Drafts\OldPhotos;
use App\Monitoring\SystemAlert;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('app:clean-up {--dry-run : Only count}')]
#[Description('Delete raw messages, photos of cancelled operations and logs that are no longer needed. Payments, receipts, operations and the audit log always stay.')]
class CleanUp extends Command
{
    private const int KEEP_DAYS = 90;

    private const int KEEP_FAILED_JOBS_DAYS = 30;

    /** It can be stopped at any point. */
    private const int AT_ONCE = 500;

    public function handle(OldPhotos $photos): int
    {
        $before = now()->toImmutable()->subDays(self::KEEP_DAYS);
        $isDryRun = (bool) $this->option('dry-run');

        $counts = ['photos' => $isDryRun ? $photos->count($before) : $photos->purge($before)];
        foreach ([
            'messages received' => fn (): Builder => $this->updates($before),
            'messages sent' => fn (): Builder => $this->outbox($before),
            'failed jobs' => fn (): Builder => DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(self::KEEP_FAILED_JOBS_DAYS)),
            'problems that are over' => fn (): Builder => SystemAlert::query()->where('closed_at', '<', $before),
        ] as $what => $query) {
            $counts[$what] = $isDryRun ? $query()->count() : $this->delete($query);
        }

        foreach ($counts as $what => $count) {
            $this->line("{$what}: {$count}");
        }
        if (! $isDryRun) {
            Log::info('Old data was deleted.', $counts);
        }

        return self::SUCCESS;
    }

    /** Of an operation: until its season has been closed for long enough. Of nothing: until it is old. */
    private function updates(CarbonImmutable $before): Builder
    {
        $drafts = fn () => DB::table('operation_drafts as d')->whereColumn('d.source_update_id', 'telegram_updates.id');

        return TelegramUpdate::query()->where('status', '!=', UpdateStatus::Received)->where('received_at', '<', $before)
            ->whereNotExists($drafts()->join('seasons as s', DB::raw('s.id'), '=', DB::raw('COALESCE(d.season_id, d.arrival_season_id)'))
                ->where(fn ($needed) => $needed->whereNull('s.closed_at')->orWhere('s.closed_at', '>=', $before)));
    }

    /** A reply to a card or a notice, or a press on it, must still find its operation. */
    private function outbox(CarbonImmutable $before): Builder
    {
        return OutboxMessage::query()->where('status', '!=', OutboxStatus::Pending)->where('created_at', '<', $before)->whereNull('draft_id')
            ->whereNotExists(DB::table('telegram_group_cards')->whereColumn('outbox_id', 'telegram_outbox.id'))
            ->whereNotExists(DB::table('announced_operations')->whereColumn('outbox_id', 'telegram_outbox.id'));
    }

    /** @param Closure(): Builder $query */
    private function delete(Closure $query): int
    {
        $count = 0;
        do {
            $ids = $query()->orderBy('id')->limit(self::AT_ONCE)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : $query()->whereIn('id', $ids)->delete();
            $count += $deleted;
        } while ($deleted > 0);

        return $count;
    }
}
