<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\OperationDraft;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a user is doing in the bot: the operation in front of them, and the question they were asked.
 *
 * @property int $id
 * @property int $link_id
 * @property int|null $draft_id
 * @property string|null $awaiting name of the field a typed answer is for
 * @property array<string, mixed> $data see Sessions
 * @property CarbonImmutable $expires_at
 * @property-read OperationDraft|null $draft
 */
#[Unguarded]
class TelegramSession extends Model
{
    public $timestamps = false;

    /** The operation in front of the user, while it can still be changed. */
    public function openDraft(): ?OperationDraft
    {
        return $this->expires_at->isFuture() && $this->draft?->isOpen() === true ? $this->draft : null;
    }

    /** @return BelongsTo<OperationDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(OperationDraft::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'expires_at' => 'immutable_datetime'];
    }
}
