<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Users\TelegramLinkService;
use App\Models\User;
use App\Telegram\Transport\TelegramUpdate;

/** Who may use the bot. Asked again for every message and press, from the database. */
final readonly class AccessGate
{
    public function __construct(private TelegramLinkService $links) {}

    /** The linked, active user who sent this in their own private chat with the bot; null for anybody else. */
    public function check(TelegramUpdate $update): ?User
    {
        return self::isPrivate($update) ? $this->links->userFor((int) $update->telegram_user_id) : null;
    }

    public static function isPrivate(TelegramUpdate $update): bool
    {
        return $update->telegram_user_id !== null
            && $update->message('chat.type') === 'private'
            && $update->message('chat.id') === $update->telegram_user_id;
    }
}
