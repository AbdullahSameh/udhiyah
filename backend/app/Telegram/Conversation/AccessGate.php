<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Team\TeamGroupService;
use App\Domain\Users\TelegramLinkService;
use App\Models\User;
use App\Telegram\Transport\TelegramUpdate;

/** Who may use the bot. Asked again for every message and press, from the database. */
final readonly class AccessGate
{
    public function __construct(private TelegramLinkService $links, private TeamGroupService $groups) {}

    /** The linked, active user who sent this in their own private chat with the bot; null for anybody else. */
    public function check(TelegramUpdate $update): ?User
    {
        return self::isPrivate($update) ? $this->user($update) : null;
    }

    /** The linked, active user who sent this in the linked group; null for anybody else and any other group. */
    public function inGroup(TelegramUpdate $update): ?User
    {
        return $this->isTeamGroup($update) ? $this->user($update) : null;
    }

    public function isTeamGroup(TelegramUpdate $update): bool
    {
        $chat = $update->message('chat.id');

        return is_int($chat) && self::isGroup($update) && $chat === $this->groups->get()->chat_id;
    }

    /** The linked, active user who sent this, wherever that was. */
    public function user(TelegramUpdate $update): ?User
    {
        return $update->telegram_user_id === null ? null : $this->links->userFor($update->telegram_user_id);
    }

    public static function isGroup(TelegramUpdate $update): bool
    {
        return in_array($update->message('chat.type'), ['group', 'supergroup'], true);
    }

    public static function isPrivate(TelegramUpdate $update): bool
    {
        return $update->telegram_user_id !== null
            && $update->message('chat.type') === 'private'
            && $update->message('chat.id') === $update->telegram_user_id;
    }
}
