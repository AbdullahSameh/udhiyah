<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Audit\AuditService;
use App\Domain\Users\Exceptions\LinkCodeInvalid;
use App\Domain\Users\TelegramLinkService;
use App\Models\User;
use App\Support\Exceptions\UserFacingException;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Everybody who isn't linked. They learn nothing, and nothing they write is kept. */
class Reception
{
    private const int WRONG_CODES_PER_HOUR = 5;

    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly TelegramOutbox $outbox,
        private readonly AuditService $audit,
    ) {}

    /** The user, if this message linked them. */
    public function receive(TelegramUpdate $update): ?User
    {
        $code = $this->code($update);
        $user = $code === null ? null : $this->link($update, $code);

        if ($user === null) {
            $update->status = UpdateStatus::Ignored;
            $update->payload = null;
        }

        return $user;
    }

    private function code(TelegramUpdate $update): ?string
    {
        if (AccessGate::isPrivate($update) && $update->kind === TelegramUpdate::MESSAGE
            && preg_match('/^\/start\s+(\S{1,64})\s*$/', $update->text(), $m) === 1
            && StartLink::read($m[1]) === null // a link of a user, passed on
            && ! RateLimiter::tooManyAttempts($this->limiterKey($update), self::WRONG_CODES_PER_HOUR)) {
            return $m[1];
        }
        $this->refuse($update);

        return null;
    }

    private function link(TelegramUpdate $update, string $code): ?User
    {
        $name = trim($update->message('from.first_name').' '.$update->message('from.last_name'));

        try {
            return $this->links->link($code, (int) $update->telegram_user_id, $name === '' ? null : $name)->user;
        } catch (UserFacingException $e) {
            if ($e instanceof LinkCodeInvalid) {
                RateLimiter::hit($this->limiterKey($update), 3600);
            }
            $this->outbox->send((int) $update->chat_id, new Message($e->userMessage()), "refuse:{$update->id}");

            return null;
        }
    }

    private function refuse(TelegramUpdate $update): void
    {
        $id = (int) $update->telegram_user_id;

        if (AccessGate::isPrivate($update) && Cache::add("telegram:refused:answer:{$id}", true, now()->addHour())) {
            $this->outbox->send((int) $update->chat_id, new Message(__('This bot is private. Ask for a link in the control panel.')), "refuse:{$update->id}");
        }
        if (Cache::add("telegram:refused:audit:{$id}", true, now()->addDay())) {
            $this->audit->recordSystem('telegram.refused', 'telegram_user', $id);
        }
    }

    private function limiterKey(TelegramUpdate $update): string
    {
        return "telegram:link:{$update->telegram_user_id}";
    }
}
