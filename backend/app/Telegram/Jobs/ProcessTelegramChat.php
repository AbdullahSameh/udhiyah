<?php

declare(strict_types=1);

namespace App\Telegram\Jobs;

use App\Telegram\Conversation\FailedUpdates;
use App\Telegram\Conversation\UpdateHandler;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Handles everything one person sent, oldest first. Two of these at once wait for each other on the row. */
class ProcessTelegramChat implements ShouldQueue
{
    use Queueable;

    public const int MAX_ATTEMPTS = 3;

    /** Seconds until the next attempt. */
    private const array BACKOFF = [5, 30];

    /** A long queue is handed to a new job, so the worker never stops this one halfway. */
    private const int MAX_SECONDS = 30;

    /** The update counts its own attempts. */
    public int $tries = 0;

    public function __construct(public readonly int $telegramUserId)
    {
        $this->onQueue('telegram');
    }

    public function handle(UpdateHandler $handler): void
    {
        $until = now()->addSeconds(self::MAX_SECONDS);
        while (($update = $this->next()) !== null) {
            if (now()->greaterThan($until)) {
                self::dispatch($this->telegramUserId);

                return;
            }
            try {
                $this->process($handler, $update);
            } catch (Throwable $e) {
                report($e); // the log masks numbers and secrets
                $attempts = $this->countFailure($update, $e);
                if ($attempts < self::MAX_ATTEMPTS) {
                    // Not thrown: the text of the exception can hold customer data, and failed_jobs would keep it.
                    $this->release(self::BACKOFF[$attempts - 1]);

                    return;
                }
            }
        }
    }

    private function next(): ?TelegramUpdate
    {
        return TelegramUpdate::query()
            ->where(['telegram_user_id' => $this->telegramUserId, 'status' => UpdateStatus::Received])
            ->orderBy('update_id')->first();
    }

    private function process(UpdateHandler $handler, TelegramUpdate $update): void
    {
        $file = $handler->prepare($update);
        try {
            DB::transaction(function () use ($handler, $update, $file): void {
                $update = TelegramUpdate::query()->lockForUpdate()->findOrFail($update->id);
                if ($update->status !== UpdateStatus::Received) {
                    return;
                }
                $handler->handle($update, $file);
                if ($update->status === UpdateStatus::Received) {
                    $update->status = UpdateStatus::Processed;
                }
                $update->processed_at = now()->toImmutable();
                $update->save();
            });
        } finally {
            if ($file !== null && is_file($file)) {
                unlink($file);
            }
        }
    }

    private function countFailure(TelegramUpdate $update, Throwable $e): int
    {
        return DB::transaction(function () use ($update, $e): int {
            $update = TelegramUpdate::query()->lockForUpdate()->findOrFail($update->id);
            $update->attempts++;
            $update->last_error = mb_substr($e::class, 0, 100);
            if ($update->attempts >= self::MAX_ATTEMPTS) {
                $update->status = UpdateStatus::Failed;
                $update->processed_at = now()->toImmutable();
                try {
                    DB::transaction(fn () => app(FailedUpdates::class)->tell($update));
                } catch (Throwable $again) {
                    report($again); // the update stays marked as failed
                }
            }
            $update->save();

            return $update->attempts;
        });
    }
}
