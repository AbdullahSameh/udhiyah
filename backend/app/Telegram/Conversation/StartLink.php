<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\DraftType;

/** A link that opens the private chat at a record or an operation. It holds references only, and says nothing about access. */
final readonly class StartLink
{
    private const string PENDING = 'pending';

    /** Operations a link may start, and whether they are about a transaction. */
    private const array STARTS = ['customer_payment' => false, 'reservation' => false, 'correction' => true, 'attach_receipt' => true];

    private function __construct(public ?string $reference = null, public ?DraftType $type = null, public bool $isPending = false) {}

    /** Null while the bot has no username: the button is left out. */
    public static function open(string $reference): ?string
    {
        return self::url($reference);
    }

    /** @param string|null $transaction the reference of the transaction it is about */
    public static function start(DraftType $type, ?string $transaction = null): ?string
    {
        return self::url(implode('-', array_filter(['n', $type->value, $transaction])));
    }

    public static function pending(): ?string
    {
        return self::url(self::PENDING);
    }

    /** Null for anything the bot didn't write. */
    public static function read(string $payload): ?self
    {
        if (strlen($payload) > 64) {
            return null;
        }
        if ($payload === self::PENDING) {
            return new self(isPending: true);
        }
        if (preg_match('/^n-([a-z_]+)(?:-(TX-\d{1,18}))?$/D', $payload, $m) === 1) {
            $reference = $m[2] ?? null;

            return (self::STARTS[$m[1]] ?? null) === ($reference !== null) ? new self($reference, DraftType::from($m[1])) : null;
        }

        return preg_match('/^[A-Z]{2,4}-\d{1,18}$/D', $payload) === 1 ? new self($payload) : null;
    }

    private static function url(string $payload): ?string
    {
        $bot = config()->string('telegram.username');

        return $bot === '' ? null : "https://t.me/{$bot}?start={$payload}";
    }
}
