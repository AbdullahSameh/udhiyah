<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\OperationDraft;
use App\Models\User;
use App\Telegram\Conversation\Asked;
use App\Telegram\Conversation\DraftMemory;

/** What was asked on one card: the same for everybody in the group. GroupCards saves it. */
final readonly class CardMemory implements DraftMemory
{
    public function __construct(private GroupCard $card) {}

    public function of(User $user): Asked
    {
        return new Asked($this->card->draft, $this->card->awaiting, $this->card->data[GroupCard::ASKED] ?? []);
    }

    public function expect(User $user, OperationDraft $draft, string $field, array $data = []): void
    {
        $this->write($field, [...$data, Asked::VERSION => $draft->version]);
    }

    public function focus(User $user, ?OperationDraft $draft): void
    {
        $this->write(null, []);
    }

    /** @param array<string, mixed> $asked */
    private function write(?string $awaiting, array $asked): void
    {
        $this->card->awaiting = $awaiting;
        $this->card->data = [...$this->card->data, GroupCard::ASKED => $asked];
    }
}
