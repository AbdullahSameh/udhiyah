<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Exceptions\InvalidReceiptFile;
use App\Models\User;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Photos that wait for the message they belong to (A-45, A-56). */
final readonly class HeldPhotos
{
    /** How long a photo waits for the next operation of the same person. */
    private const int SECONDS = 120;

    public function __construct(private DraftService $drafts, private TeamMessages $group) {}

    public function hold(TelegramUpdate $update, User $user): HeldPhoto
    {
        $album = $update->message('media_group_id');

        return HeldPhoto::query()->createOrFirst(['chat_id' => $update->chat_id, 'message_id' => $update->message('message_id')], [
            'user_id' => $user->id,
            'file_id' => $update->fileId(),
            'album' => is_string($album) ? $album : null,
            'is_too_big' => $update->fileIsTooBig(),
            'sent_at' => self::sentAt($update),
            'created_at' => now(),
        ])->refresh();
    }

    /** The photo the card of this operation asks about. */
    public function ofDraft(OperationDraft $draft): ?HeldPhoto
    {
        return HeldPhoto::query()->firstWhere('draft_id', $draft->id);
    }

    /** Whether the question about its photo can be asked now. While the kind isn't known, it waits. */
    public function isAsked(OperationDraft $draft): bool
    {
        return $draft->isOpen() && $draft->type !== null && $this->ofDraft($draft) !== null;
    }

    /**
     * Gives an operation the photo that was sent just before its message. Returns what has to be said about it: with
     * more than one, or one that is too big, none is taken.
     */
    public function claim(OperationDraft $draft, TelegramUpdate $update, User $user): ?string
    {
        if (! $this->canHaveOne($draft)) {
            return null; // it waits for the next operation
        }
        $sent = self::sentAt($update);
        $photos = HeldPhoto::query()->where(['user_id' => $user->id, 'chat_id' => $update->chat_id])->whereNull('draft_id')
            ->whereBetween('sent_at', [$sent->subSeconds(self::SECONDS), $sent])->orderBy('id')->lockForUpdate()->get();
        $photo = $photos->first();
        if ($photo === null) {
            return null;
        }
        if ($photos->count() > 1) {
            $photos->each(fn (HeldPhoto $p) => $p->delete());

            return __('More than one photo arrived. Send the right receipt as a reply to this card.');
        }

        return $this->give($photo, $draft);
    }

    /** Gives a photo to the open card it was sent under. Returns what has to be said about it. */
    public function give(HeldPhoto $photo, OperationDraft $draft): ?string
    {
        if ($photo->is_too_big) {
            $photo->delete();

            return (new InvalidReceiptFile)->userMessage();
        }
        $photo->update(['draft_id' => $draft->id, 'is_refused' => false]);

        return null;
    }

    /** It takes a receipt, as far as that is known, and has none. */
    public function canHaveOne(OperationDraft $draft): bool
    {
        return $draft->isOpen() && $this->drafts->acceptsReceipts($draft) && ! $draft->attachments()->exists();
    }

    /** The operation is finished or got a receipt another way: the photo is forgotten. If it takes none, the photo is free again. */
    public function settle(OperationDraft $draft): void
    {
        $photo = HeldPhoto::query()->where('draft_id', $draft->id);
        if (! $draft->isOpen() || $draft->attachments()->exists()) {
            $photo->delete();
        } elseif (! $this->drafts->acceptsReceipts($draft)) {
            $photo->update(['draft_id' => null]);
        }
    }

    /** "No": the next operation may ask about it for the rest of its two minutes. */
    public function refuse(HeldPhoto $photo): void
    {
        $photo->update(['draft_id' => null, 'is_refused' => true]);
    }

    /**
     * Forgets photos that nothing followed, and says so: whoever sent one may believe that it was enough. Counted from
     * their arrival, and never while a message of the same person still waits for the worker.
     */
    public function expire(): void
    {
        HeldPhoto::query()->whereIn('draft_id', OperationDraft::query()->whereNotIn('state', DraftState::open())->select('id'))->delete();
        DB::transaction(function (): void {
            $photos = HeldPhoto::query()->whereNull('draft_id')->where('created_at', '<', now()->subSeconds(self::SECONDS))
                ->whereNotExists(TelegramUpdate::query()->selectRaw('1')->join('telegram_links', 'telegram_links.telegram_user_id', '=', 'telegram_updates.telegram_user_id')
                    ->whereColumn('telegram_links.user_id', 'telegram_held_photos.user_id')->where('telegram_updates.status', UpdateStatus::Received))
                ->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->get();
            foreach ($photos->groupBy(fn (HeldPhoto $p) => $p->album ?? "m{$p->message_id}") as $album) {
                $album->each(fn (HeldPhoto $p) => $p->delete());
                $first = $album->firstOrFail();
                if (! $first->is_refused) {
                    $this->group->post(fn () => new Message(__('A photo arrived without any details, and nothing was recorded. If it was a receipt, write the name of the customer, the mobile number and the amount.')),
                        "photo:{$first->id}", new SendOptions(replyTo: $first->message_id));
                }
            }
        });
    }

    private static function sentAt(TelegramUpdate $update): CarbonImmutable
    {
        return CarbonImmutable::parse('@'.(int) $update->message('date'));
    }
}
