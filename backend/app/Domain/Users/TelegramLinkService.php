<?php

declare(strict_types=1);

namespace App\Domain\Users;

use App\Domain\Audit\AuditService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Domain\Users\Exceptions\LinkCodeInvalid;
use App\Domain\Users\Exceptions\TelegramAccountTaken;
use App\Models\User;

/** One Telegram account per user, and one user per Telegram account. */
final readonly class TelegramLinkService
{
    public const int CODE_MINUTES = 15;

    private const int CODE_LENGTH = 8;

    /** Without 0, O, 1, I and L, which look alike. */
    private const string CODE_CHARACTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private AuditService $audit) {}

    /** The code is returned once and can't be read again. A new one replaces the old one. */
    public function issueCode(ActorContext $actor, User $user): string
    {
        $actor->assertActive();
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_CHARACTERS[random_int(0, strlen(self::CODE_CHARACTERS) - 1)];
        }

        Transactions::run(fn () => TelegramLinkCode::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['code_hash' => self::hash($code), 'expires_at' => now()->addMinutes(self::CODE_MINUTES)],
        ));

        return $code;
    }

    public function link(string $code, int $telegramUserId, ?string $telegramName): TelegramLink
    {
        return Transactions::run(function () use ($code, $telegramUserId, $telegramName): TelegramLink {
            $issued = TelegramLinkCode::query()->with('user')->where('code_hash', self::hash($code))->lockForUpdate()->first();

            if ($issued === null || $issued->expires_at->isPast() || ! $issued->user->is_active) {
                throw new LinkCodeInvalid;
            }
            if (TelegramLink::query()->where('user_id', $issued->user_id)->orWhere('telegram_user_id', $telegramUserId)->exists()) {
                throw new TelegramAccountTaken;
            }

            $link = TelegramLink::create([
                'user_id' => $issued->user_id,
                'telegram_user_id' => $telegramUserId,
                'telegram_name' => $telegramName === null ? null : mb_substr($telegramName, 0, 150),
                'linked_at' => now(),
            ]);
            $issued->delete();
            $this->audit->record(ActorContext::telegram($issued->user), 'telegram.linked', 'user', $issued->user_id, after: ['telegram_user_id' => $telegramUserId]);

            return $link;
        });
    }

    public function unlink(ActorContext $actor, User $user): void
    {
        $actor->assertActive();

        Transactions::run(function () use ($actor, $user): void {
            $link = TelegramLink::query()->where('user_id', $user->id)->lockForUpdate()->first();

            if ($link !== null) {
                $link->delete();
                $this->audit->record($actor, 'telegram.unlinked', 'user', $user->id, before: ['telegram_user_id' => $link->telegram_user_id]);
            }
        });
    }

    /** Null for an account nobody linked, and for a user who was deactivated. */
    public function userFor(int $telegramUserId): ?User
    {
        $user = TelegramLink::query()->with('user')->firstWhere('telegram_user_id', $telegramUserId)?->user;

        return $user?->is_active === true ? $user : null;
    }

    private static function hash(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }
}
