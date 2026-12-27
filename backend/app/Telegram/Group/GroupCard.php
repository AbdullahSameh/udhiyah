<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\OperationDraft;
use App\Models\User;
use App\Telegram\Transport\OutboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The message in the team group that shows one operation.
 *
 * @property int $draft_id
 * @property int|null $outbox_id the newest message of the card
 * @property int $source_message_id what was written in the group
 * @property string|null $awaiting name of the field a typed answer is for
 * @property array<string, mixed> $data by the constants below
 * @property int $touched_by_user_id who wrote, pressed or answered last
 * @property CarbonImmutable $touched_at
 * @property string|null $shown version and state of the operation the message shows
 * @property-read OperationDraft $draft
 * @property-read OutboxMessage|null $message
 */
#[Unguarded]
class GroupCard extends Model
{
    /** What was asked: see Asked. */
    public const string ASKED = 'asked';

    /** The version in which the bot only guessed that a message is an operation, and nobody answered yet. */
    public const string GUESSED = 'guessed';

    /** The question for which the bot already said how to answer it. */
    public const string HINTED = 'hinted';

    /** The album of which more than one photo came: the rest of it is not asked about either. */
    public const string ALBUM = 'album';

    /** Older messages of this card that still have to lose their buttons. */
    public const string SHRINK = 'shrink';

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'telegram_group_cards';

    protected $primaryKey = 'draft_id';

    public static function stateOf(OperationDraft $draft): string
    {
        return "{$draft->version}:{$draft->state->value}";
    }

    public function touchedBy(User $user): void
    {
        $this->touched_by_user_id = $user->id;
        $this->touched_at = now()->toImmutable();
    }

    /** @return BelongsTo<OperationDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(OperationDraft::class);
    }

    /** @return BelongsTo<OutboxMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(OutboxMessage::class, 'outbox_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array', 'touched_at' => 'immutable_datetime'];
    }
}
