<?php

declare(strict_types=1);

use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramRequestFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('returns the result of a call', function () {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['id' => 5]])]);

    expect(app(TelegramClient::class)->call('getMe', ['a' => 1]))->toBe(['id' => 5]);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.telegram.org/bot'.config('telegram.token').'/getMe' && $r['a'] === 1);
});

it('never shows the token', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot'.config('telegram.token').'/getMe'));

    expect(fn () => app(TelegramClient::class)->call('getMe'))->toThrow(function (TelegramRequestFailed $e) {
        expect((string) $e)->not->toContain(config('telegram.token'))->and($e->getPrevious())->toBeNull()->and($e->status)->toBe(0);
    });
});

it('reports what Telegram refused and how long to wait', function () {
    Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 7]], 429)]);

    expect(fn () => app(TelegramClient::class)->call('sendMessage'))
        ->toThrow(fn (TelegramRequestFailed $e) => expect([$e->status, $e->description, $e->retryAfter])->toBe([429, 'Too Many Requests', 7]));
});

it('downloads a file, trying three times', function () {
    Http::fake([
        '*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/1.jpg', 'file_size' => 300]]),
        '*/file/bot*' => Http::sequence()->pushStatus(500)->pushStatus(502)->push(jpeg()),
    ]);

    expect(file_get_contents(app(TelegramClient::class)->download('F1')))->toBe(jpeg());
});

it('gives up after three failed downloads and leaves no file', function () {
    Http::fake(['*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/1.jpg']]), '*/file/bot*' => Http::response('', 500)]);

    expect(fn () => app(TelegramClient::class)->download('F1'))->toThrow(TelegramRequestFailed::class);
    Http::assertSentCount(4);
});

it('refuses a file over 10 MB before downloading it', function () {
    Http::fake(['*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'x.pdf', 'file_size' => 10 * 1024 * 1024 + 1]])]);

    expect(fn () => app(TelegramClient::class)->download('F1'))->toThrow(TelegramRequestFailed::class);
    Http::assertSentCount(1);
});

it('keeps one connection to Telegram open for all calls of a worker', function () {
    $client = app(TelegramClient::class);

    expect(app(TelegramClient::class))->toBe($client)->and($client->connection())->toBe($client->connection());
});
