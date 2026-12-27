<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use RuntimeException;

/** Made without the original exception: its text has the address of the request, and that contains the token. */
final class TelegramRequestFailed extends RuntimeException
{
    /**
     * @param  int  $status  the HTTP status, or 0 when Telegram wasn't reached
     * @param  int|null  $migratedTo  the new id of a group that became a supergroup
     */
    public function __construct(public readonly int $status, public readonly string $description, public readonly ?int $retryAfter = null, public readonly ?int $migratedTo = null)
    {
        parent::__construct("Telegram: {$status} {$description}");
    }

    /** Worth trying again later: the network, Telegram itself, or too many messages at once. */
    public function isTemporary(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
