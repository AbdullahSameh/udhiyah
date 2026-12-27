<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\OperationDraft;
use App\Models\User;

/** Remembers what was asked: per person in a private chat (Sessions), per card in the team group (CardMemory). */
interface DraftMemory
{
    /** Null when nothing was asked yet. */
    public function of(User $user): ?Asked;

    /** @param array<string, mixed> $data by the constants of Asked */
    public function expect(User $user, OperationDraft $draft, string $field, array $data = []): void;

    /** Nothing is asked. A photo sent now is for this operation. */
    public function focus(User $user, ?OperationDraft $draft): void;
}
