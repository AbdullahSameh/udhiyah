<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored file. It is on a private disk and only shown through a signed link.
 *
 * @property int $id
 * @property string $disk
 * @property string $path
 * @property string $mime taken from the content, never from the file name
 * @property int $size in bytes
 * @property string $sha256
 * @property string $kind image, audio or document
 * @property int $uploaded_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $purged_at
 */
#[Unguarded]
class Attachment extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
        ];
    }
}
