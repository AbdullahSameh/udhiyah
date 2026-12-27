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

    /** Marks a stored message whose text was left out. */
    public const string HINT = 'hint';

    /** Marks the number of a message that another person wrote. */
    public const string TO_OTHER = 'to_other';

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

    /** A document of a kind that can't be a receipt, such as a photo an iPhone sent as a file. */
    public function hasUnusableFile(): bool
    {
        return $this->kind === self::MESSAGE && is_array($this->message('document')) && $this->fileId() === null;
    }

    /** It answers another person, not the bot and not their own message. */
    public function isReplyToOther(): bool
    {
        return $this->message('reply_to_message.'.self::TO_OTHER) === true;
    }

    /** The same message in the chat with this id. */
    public function inChat(int $chat): self
    {
        $payload = (array) $this->payload;
        data_set($payload, ($this->kind === self::PRESS ? self::PRESS.'.message' : $this->kind).'.chat.id', $chat);

        return $this->fill(['chat_id' => $chat, 'payload' => $payload]);
    }

    public function fileIsTooBig(): bool
    {
        return (int) $this->message('document.file_size') > ReceiptService::MAX_BYTES;
    }

    /**
     * For something in the group whose text wasn't stored, because the bot only has to say how to answer.
     *
     * @return bool|null whether it is said every time; null for everything else
     */
    public function hint(): ?bool
    {
        $isSure = $this->payload[self::HINT] ?? null;

        return is_bool($isSure) ? $isSure : null;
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
