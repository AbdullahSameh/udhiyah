<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\OperationDraft;
use App\Domain\Users\TelegramLink;
use App\Models\User;

/** Remembers for an hour what a user was asked (A-31). */
final class Sessions
{
    private const int MINUTES = 60;

    /** The text a list was searched with, for its other pages and for "new customer". */
    public const string SEARCH = 'search';

    /** The version of the operation that the question was about. */
    public const string VERSION = 'version';

    /** An amount that is being split: see SplitEditor. */
    public const string SPLIT = 'split';

    public function of(User $user): ?TelegramSession
    {
        return TelegramSession::query()->with('draft')->firstWhere('link_id', $this->linkId($user));
    }

    /** @param array<string, mixed> $data */
    public function expect(User $user, OperationDraft $draft, string $field, array $data = []): void
    {
        $this->write($user, $draft, $field, [...$data, self::VERSION => $draft->version]);
    }

    /** Nothing is asked. A photo sent now is for this operation. */
    public function focus(User $user, ?OperationDraft $draft): void
    {
        $this->write($user, $draft, null, []);
    }

    public function remember(User $user, string $search): void
    {
        $this->write($user, null, null, [self::SEARCH => $search]);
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
