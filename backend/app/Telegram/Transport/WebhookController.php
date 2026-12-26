<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Stores the update and answers. An error answers 500, and Telegram sends the update again. */
class WebhookController
{
    public function __invoke(Request $request, UpdateStore $updates, string $path): Response
    {
        abort_unless($this->matches(config()->string('telegram.webhook_path'), $path), 404);
        abort_unless($this->matches(config()->string('telegram.webhook_secret'), (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        // Not from the request object: the framework trims what is in there.
        $update = json_decode((string) $request->getContent(), true);
        abort_unless(is_array($update) && is_int($update['update_id'] ?? null), 400);
        $updates->store($update);

        return response('');
    }

    private function matches(string $configured, string $given): bool
    {
        return $configured !== '' && hash_equals($configured, $given);
    }
}
