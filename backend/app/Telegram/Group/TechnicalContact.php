<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Team\TeamGroupService;
use App\Domain\Users\TelegramLink;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\TelegramOutbox;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;

/** The person who hears in private about technical problems: who linked the team group, otherwise the first active user with Telegram (D-47). */
final readonly class TechnicalContact
{
    use Localizable;

    public function __construct(private TeamGroupService $groups, private TelegramOutbox $outbox) {}

    /**
     * @param  Closure(): string  $text  made in their language
     * @param  string  $key  what it is about; the same can happen again
     * @return bool false when there is nobody to tell
     */
    public function tell(Closure $text, string $key): bool
    {
        $linker = $this->groups->get()->linkedBy;
        $link = $linker?->is_active === true ? $linker->telegramLink : null;
        $link ??= TelegramLink::query()->whereHas('user', fn ($user) => $user->where('is_active', true))->orderBy('id')->first();
        if ($link === null) {
            return false;
        }
        $this->withLocale($link->user->locale, fn () => $this->outbox->send($link->telegram_user_id, new Message($text()), "{$key}:".Str::ulid()));

        return true;
    }
}
