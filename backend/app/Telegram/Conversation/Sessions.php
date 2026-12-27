<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\OperationDraft;
use App\Domain\Users\TelegramLink;
use App\Models\User;

/** Remembers for an hour what a user was asked (A-31). */
final class Sessions implements DraftMemory
{
    private const int MINUTES = 60;

    public function of(User $user): ?Asked
    {
        $session = TelegramSession::query()->with('draft')->firstWhere('link_id', $this->linkId($user));

        return $session === null ? null : new Asked($session->expires_at->isFuture() ? $session->draft : null, $session->awaiting, $session->data);
    }

    public function expect(User $user, OperationDraft $draft, string $field, array $data = []): void
    {
        $this->write($user, $draft, $field, [...$data, Asked::VERSION => $draft->version]);
    }

    public function focus(User $user, ?OperationDraft $draft): void
    {
        $this->write($user, $draft, null, []);
    }

    public function remember(User $user, string $search): void
    {
        $this->write($user, null, null, [Asked::SEARCH => $search]);
    }

    /** @param array<string, mixed> $data */
    private function write(User $user, ?OperationDraft $draft, ?string $awaiting, array $data): void
    {
        TelegramSession::query()->updateOrCreate(['link_id' => $this->linkId($user)], [
            'draft_id' => $draft?->id,
            'awaiting' => $awaiting,
            'data' => $data,
            'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
    }

    private function linkId(User $user): int
    {
        return TelegramLink::query()->where('user_id', $user->id)->firstOrFail()->id;
    }
}
