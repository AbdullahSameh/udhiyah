<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Domain\Finance\ReceiptService;
use Closure;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The only class that talks to Telegram. Never call it inside a database transaction. */
class TelegramClient
{
    private const string HOST = 'https://api.telegram.org';

    private const int DOWNLOAD_ATTEMPTS = 3;

    private ?Closure $connection = null;

    /** The part of the token before the colon. */
    public function botId(): int
    {
        return (int) strtok(config()->string('telegram.token'), ':');
    }

    /** @param array<string, mixed> $params */
    public function call(string $method, array $params = [], int $timeout = 15): mixed
    {
        $response = $this->send(fn () => $this->request()->timeout($timeout)->asJson()->post(self::HOST.'/bot'.config()->string('telegram.token')."/{$method}", $params));

        if ($response->json('ok') !== true) {
            throw new TelegramRequestFailed(
                $response->successful() ? 500 : $response->status(),
                mb_substr((string) $response->json('description'), 0, 200),
                $response->json('parameters.retry_after'),
                $response->json('parameters.migrate_to_chat_id'),
            );
        }

        return $response->json('result');
    }

    /** The path of a temporary file. Whoever asked for it deletes it. */
    public function download(string $fileId): string
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        if ((int) ($file['file_size'] ?? 0) > ReceiptService::MAX_BYTES) {
            throw new TelegramRequestFailed(400, 'file is too big');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->send(fn () => $this->request()->timeout(20)->get(self::HOST.'/file/bot'.config()->string('telegram.token').'/'.$file['file_path']));
                if (! $response->successful()) {
                    throw new TelegramRequestFailed($response->status(), 'download failed');
                }
                $path = (string) tempnam(sys_get_temp_dir(), 'tg');
                file_put_contents($path, $response->body());

                return $path;
            } catch (TelegramRequestFailed $e) {
                if ($attempt === self::DOWNLOAD_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /** The same one for every request, so a new connection isn't opened each time: that takes longer than the request itself. */
    public function connection(): Closure
    {
        return $this->connection ??= Utils::chooseHandler()(...);
    }

    private function request(): PendingRequest
    {
        return Http::setHandler($this->connection())->connectTimeout(5);
    }

    /** @param callable(): Response $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new TelegramRequestFailed(0, 'no connection');
        }
    }
}
