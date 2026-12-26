<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Finance\Attachment;
use App\Domain\Seasons\Season;
use App\Domain\Shared\Channel;
use App\Domain\Shared\HasReference;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An operation someone started. Nothing of it counts until PostingService saves it.
 *
 * @property int $id
 * @property DraftType|null $type null: a message whose kind nobody chose yet
 * @property DraftState $state
 * @property int $version
 * @property int|null $season_id never changes once it is set (A-38)
 * @property int|null $arrival_season_id the current season when it was opened; it decides once the kind is chosen (A-38)
 * @property Channel $channel
 * @property int|null $source_update_id
 * @property string|null $source_text
 * @property array<string, mixed> $answers read them with given()
 * @property list<string> $accepted_warnings
 * @property string|null $basis
 * @property bool $receipt_missing a photo was sent but didn't arrive: nothing is saved until someone sends it again or says it isn't needed
 * @property array{records: list<array{type: string, id: int, reference: string}>}|null $result
 * @property int $created_by_user_id
 * @property int $updated_by_user_id
 * @property CarbonImmutable|null $posted_at
 * @property int|null $confirmed_by_user_id
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Season|null $season
 * @property-read User $createdBy
 * @property-read User $updatedBy
 * @property-read User|null $confirmedBy
 * @property-read User|null $cancelledBy
 * @property-read Collection<int, Attachment> $attachments
 */
#[Unguarded]
class OperationDraft extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'DR';
    }

    public function isOpen(): bool
    {
        return in_array($this->state, DraftState::open(), true);
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function unfinished(Builder $query): void
    {
        $query->whereIn('state', DraftState::open());
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function inSeason(Builder $query, int $seasonId): void
    {
        $query->where(fn (Builder $q) => $q->where('season_id', $seasonId)
            ->orWhere(fn (Builder $open) => $open->whereNull('season_id')->whereNull('type')->where('arrival_season_id', $seasonId)));
    }

    public function given(): Answers
    {
        return new Answers($this->answers, $this->season_id);
    }

    public function accepts(DraftWarning $warning): bool
    {
        return in_array($warning->value, $this->accepted_warnings, true);
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    /** @return BelongsToMany<Attachment, $this> */
    public function attachments(): BelongsToMany
    {
        return $this->belongsToMany(Attachment::class, 'operation_draft_attachments', 'draft_id', 'attachment_id')->orderBy('attachments.id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => DraftType::class,
            'state' => DraftState::class,
            'channel' => Channel::class,
            'answers' => 'array',
            'accepted_warnings' => 'array',
            'receipt_missing' => 'boolean',
            'result' => 'array',
            'posted_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
