<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Finance\Attachment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Photos of cancelled operations. The file goes, the row stays and says when (D-46). */
final readonly class OldPhotos
{
    private const int AT_ONCE = 500;

    public function count(CarbonImmutable $before): int
    {
        return $this->query($before)->count();
    }

    /** @return int how many files were deleted */
    public function purge(CarbonImmutable $before): int
    {
        $count = 0;
        do {
            // Marked first: a file without its row would never be found again, a row without its file is what we want.
            $photos = DB::transaction(function () use ($before) {
                $photos = $this->query($before)->orderBy('id')->limit(self::AT_ONCE)->lockForUpdate()->get();
                Attachment::query()->whereKey($photos->modelKeys())->update(['purged_at' => now()]);

                return $photos;
            });
            $photos->each(fn (Attachment $photo) => rescue(fn () => Storage::disk($photo->disk)->delete($photo->path)));
            $count += $photos->count();
        } while ($photos->count() === self::AT_ONCE);

        return $count;
    }

    /** @return Builder<Attachment> */
    private function query(CarbonImmutable $before): Builder
    {
        $links = fn () => DB::table('operation_draft_attachments as l')->join('operation_drafts as d', 'd.id', '=', 'l.draft_id')->whereColumn('l.attachment_id', 'attachments.id');

        return Attachment::query()->whereNull('purged_at')
            ->whereExists($links())
            ->whereNotExists($links()->where(fn ($used) => $used->where('d.state', '!=', DraftState::Cancelled->value)->orWhere('d.cancelled_at', '>', $before)))
            ->whereNotExists(DB::table('receipts')->whereColumn('receipts.attachment_id', 'attachments.id'));
    }
}
