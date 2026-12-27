<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use Carbon\CarbonImmutable;

/** What Telegram says about the address it sends messages to. */
final readonly class WebhookState
{
    public function __construct(
        public bool $isSet,
        public bool $isOurs,
        public int $waiting,
        public ?CarbonImmutable $lastErrorAt,
        public ?string $lastError,
    ) {}
}
