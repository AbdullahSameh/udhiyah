<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Domain\Finance\ReceiptService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One update as Telegram sent it.
 *
 * @property int $id
 * @property int $bot_id
 * @property int $update_id
 * @property string $kind message, edited_message, callback_query or other
 * @property int|null $telegram_user_id
 * @property int|null $chat_id
 * @property array<string, mixed>|null $payload emptied when the sender isn't one of us
 * @property UpdateStatus $status
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 */
#[Unguarded]
class TelegramUpdate extends Model
{
    public const string MESSAGE = 'message';

    public const string EDITED = 'edited_message';

    public const string PRESS = 'callback_query';

    public const array KINDS = [self::MESSAGE, self::EDITED, self::PRESS];

    public $timestamps = false;

    /** The message that was sent, or the one with the pressed button. */
    public function message(string $key): mixed
    {
        return data_get($this->payload, ($this->kind === self::PRESS ? self::PRESS.'.message' : $this->kind).".{$key}");
    }

    /** The text of a message, or the caption of a photo or file. */
    public function text(): string
    {
        $text = $this->message('text') ?? $this->message('caption');

        return is_string($text) ? $text : '';
    }

    /** Telegram's id of the photo or PDF that was sent. Null when there is none that could be a receipt. */
    public function fileId(): ?string
    {
        if ($this->kind !== self::MESSAGE) {
            return null;
        }
        $sizes = $this->message('photo');
        $id = match (true) {
            is_array($sizes) && $sizes !== [] => data_get(array_last($sizes), 'file_id'), // the largest one
            isset(ReceiptService::TYPES[(string) $this->message('document.mime_type')]) => $this->message('document.file_id'),
            default => null,
        };

        return is_string($id) ? $id : null;
    }

    public function fileIsTooBig(): bool
    {
        return (int) $this->message('document.file_size') > ReceiptService::MAX_BYTES;
    }

    /** The data of the pressed button. */
    public function press(string $key): string
    {
        $value = data_get($this->payload, self::PRESS.".{$key}");

        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => UpdateStatus::class,
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
