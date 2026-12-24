<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Who is acting, and from where. Every domain service method takes one. */
final readonly class ActorContext
{
    public function __construct(
        public User $user,
        public Channel $channel,
        public ?int $draftId = null,
    ) {}

    public static function panel(User $user): self
    {
        return new self($user, Channel::Panel);
    }

    public static function telegram(User $user, ?int $draftId = null): self
    {
        return new self($user, Channel::Telegram, $draftId);
    }

    /** There are no roles: being active is the only condition (D-30). */
    public function assertActive(): void
    {
        if (! $this->user->is_active) {
            throw new AuthorizationException;
        }
    }
}
