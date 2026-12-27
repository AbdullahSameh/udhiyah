<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

/** How a message is sent, and what it is about. */
final readonly class SendOptions
{
    public function __construct(
        public bool $silent = false,
        /** It can't be forwarded or saved. */
        public bool $protected = false,
        /** The id of a message in the same chat. When it is gone, the message is sent without it. */
        public ?int $replyTo = null,
        public ?int $draftId = null,
    ) {}

    /** @return array<string, mixed> parameters of sendMessage */
    public function toParams(): array
    {
        return [
            ...($this->silent ? ['disable_notification' => true] : []),
            ...($this->protected ? ['protect_content' => true] : []),
            ...($this->replyTo === null ? [] : ['reply_parameters' => ['message_id' => $this->replyTo, 'allow_sending_without_reply' => true]]),
        ];
    }
}
