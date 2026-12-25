<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links a file to the transaction it proves.
 *
 * @property int $id
 * @property int $transaction_id
 * @property int $attachment_id
 * @property int $linked_by_user_id
 * @property CarbonImmutable $linked_at
 * @property-read FinancialTransaction $transaction
 * @property-read Attachment $attachment
 */
#[Unguarded]
class Receipt extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<FinancialTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'transaction_id');
    }

    /** @return BelongsTo<Attachment, $this> */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['linked_at' => 'immutable_datetime'];
    }
}
