<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Drafts\DraftSweeper;
use App\Domain\Team\TeamGroup;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:sweep')]
#[Description('Pick up messages and answers whose job was lost, and cancel operations left empty for 12 hours. Runs every minute.')]
class TelegramSweep extends Command
{
    private const int WAIT_SECONDS = 60;

    public function handle(DraftSweeper $drafts): int
    {
        TelegramUpdate::query()
            ->where('status', UpdateStatus::Received)
            ->where('received_at', '<', now()->subSeconds(self::WAIT_SECONDS))
            ->distinct()->pluck('telegram_user_id')
            ->each(fn (int $user) => ProcessTelegramChat::dispatch($user));

        // A group has a number below zero. Another one is linked by now, or none.
        OutboxMessage::query()->where('status', OutboxStatus::Pending)->where('chat_id', '<', 0)
            ->whereNotIn('chat_id', TeamGroup::query()->whereNotNull('chat_id')->select('chat_id'))
            ->update(['status' => OutboxStatus::Failed, 'last_error' => 'The group is no longer linked.']);

        if (OutboxMessage::query()->sendable()->where('next_attempt_at', '<=', now())->exists()) {
            SendTelegramOutbox::dispatch();
        }

        $drafts->sweep();

        return self::SUCCESS;
    }
}
