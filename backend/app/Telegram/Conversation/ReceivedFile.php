<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Finance\Attachment;
use App\Domain\Finance\Exceptions\InvalidReceiptFile;
use App\Domain\Finance\ReceiptService;
use App\Domain\Shared\ActorContext;
use App\Support\Exceptions\UserFacingException;

/** A photo or PDF someone sent, stored, or the reason why it isn't. */
final readonly class ReceivedFile
{
    /** @param bool $isRefused it arrived, but it can't be a receipt: sending it again changes nothing */
    private function __construct(public ?Attachment $attachment, public ?string $problem, public bool $isRefused) {}

    /** @param string|null $path null: Telegram did not deliver it, or it is too big to fetch */
    public static function take(ActorContext $actor, ?string $path, bool $isTooBig): self
    {
        if ($isTooBig) {
            return new self(null, (new InvalidReceiptFile)->userMessage(), true);
        }
        if ($path === null) {
            return new self(null, __('I could not download the photo. Send it again.'), false);
        }
        try {
            return new self(app(ReceiptService::class)->store($actor, $path), null, false);
        } catch (UserFacingException $e) {
            return new self(null, $e->userMessage(), true);
        }
    }
}
