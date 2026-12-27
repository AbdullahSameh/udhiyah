<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/** What a server has: an https address and two long secrets. */
beforeEach(fn () => config([
    'app.url' => 'https://panel.example.com',
    'telegram.webhook_path' => str_repeat('p', 40),
    'telegram.webhook_secret' => str_repeat('s', 40),
]));

/** @param array<string, mixed> $info */
function fakeWebhookInfo(array $info): void
{
    Http::fake(['*/getWebhookInfo' => Http::response(['ok' => true, 'result' => $info]), '*' => Http::response(['ok' => true, 'result' => true])]);
}

it('connects the bot with the secret and only the kinds we read', function () {
    fakeWebhookInfo([]);
    $this->artisan('telegram:webhook set')->assertSuccessful();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook')
        && $r['url'] === 'https://panel.example.com/telegram/webhook/'.str_repeat('p', 40)
        && $r['secret_token'] === str_repeat('s', 40)
        && $r['allowed_updates'] === ['message', 'edited_message', 'callback_query']
        && $r['max_connections'] === 5 && $r['drop_pending_updates'] === false);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/setMyCommands'));
});

it('refuses what Telegram or a stranger could misuse', function (array $config) {
    Http::fake();
    config($config);
    $this->artisan('telegram:webhook set')->assertFailed();
    Http::assertNothingSent();
})->with([
    'no https' => [['app.url' => 'http://panel.example.com']],
    'short path' => [['telegram.webhook_path' => str_repeat('p', 31)]],
    'short secret' => [['telegram.webhook_secret' => 'short']],
    'secret with other signs' => [['telegram.webhook_secret' => str_repeat('s', 40).'/']],
    'no token' => [['telegram.token' => '']],
]);

it('says whether the address is ours, and never shows a secret', function (string $url, string $expected) {
    fakeWebhookInfo(['url' => $url, 'pending_update_count' => 3, 'last_error_date' => now()->timestamp, 'last_error_message' => 'Wrong response']);
    Artisan::call('telegram:webhook info');

    expect(Artisan::output())->toContain($expected)->toContain('3')->toContain('Wrong response')
        ->not->toContain(str_repeat('p', 40))->not->toContain(str_repeat('s', 40))->not->toContain(config('telegram.token'));
})->with([
    ['https://panel.example.com/telegram/webhook/'.str_repeat('p', 40), 'connected to this server'],
    ['https://other.example.com/x', 'connected to another address'],
    ['', 'not connected'],
]);

it('disconnects without losing what waits', function () {
    fakeWebhookInfo([]);
    $this->artisan('telegram:webhook remove')->assertSuccessful();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deleteWebhook') && $r['drop_pending_updates'] === false);
});

it('names a wrong action and an answer of Telegram', function () {
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);
    $this->artisan('telegram:webhook connect')->assertFailed();
    $this->artisan('telegram:webhook set')->expectsOutputToContain('Unauthorized')->assertFailed();
});
