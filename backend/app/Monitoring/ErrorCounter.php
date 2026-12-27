<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Support\Exceptions\UserFacingException;
use App\Telegram\Transport\TelegramRequestFailed;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** How many unexpected errors there were since it was last quiet for an hour. */
class ErrorCounter
{
    private const string KEY = 'monitoring:errors';

    /** Counting an error must never cause one. */
    public function add(?Throwable $e = null): void
    {
        // A refusal is an answer, and a short break of the network is tried again.
        if ($e instanceof UserFacingException || ($e instanceof TelegramRequestFailed && $e->isTemporary())) {
            return;
        }
        try {
            Cache::put(self::KEY, $this->recent() + 1, now()->addHour());
        } catch (Throwable) {
        }
    }

    public function recent(): int
    {
        return (int) Cache::get(self::KEY, 0);
    }
}
