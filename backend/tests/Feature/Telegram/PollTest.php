<?php

declare(strict_types=1);

use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/** @return array<int, array<string, mixed>> the bodies sent to getUpdates */
function updateRequests(): array
{
    return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/getUpdates'))->map(fn (array $pair) => $pair[0]->data())->values()->all();
}

it('asks for the next updates only after storing these', function () {
    Http::fake([
        '*/getUpdates' => Http::sequence()
            ->push(['ok' => true, 'result' => [messageUpdate(7, 'أ'), messageUpdate(8, 'ب')]])
            ->push(['ok' => true, 'result' => []]),
        '*' => Http::response(['ok' => true, 'result' => true]),
    ]);

    $this->artisan('telegram:poll', ['--times' => 2])->assertSuccessful();

    [$first, $second] = updateRequests();
    expect($first)->not->toHaveKey('offset')->and($first['allowed_updates'])->toBe(['message', 'edited_message', 'callback_query'])
        ->and($second['offset'])->toBe(9)->and(TelegramUpdate::count())->toBe(2);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deleteWebhook'));
});

it('confirms nothing to Telegram when storing fails', function () {
    Http::fake(['*/getUpdates' => Http::response(['ok' => true, 'result' => [messageUpdate(7, 'أ')]]), '*' => Http::response(['ok' => true, 'result' => true])]);
    $this->mock(UpdateStore::class)->shouldReceive('store')->andThrow(new RuntimeException('database down'));

    expect(fn () => $this->artisan('telegram:poll', ['--times' => 2])->run())->toThrow(RuntimeException::class, 'database down')
        ->and(updateRequests())->toHaveCount(1)->and(updateRequests()[0])->not->toHaveKey('offset');
});

it('stops when another program reads the same bot, and never runs in production', function () {
    Http::fake(['*/getUpdates' => Http::response(['ok' => false, 'error_code' => 409, 'description' => 'Conflict'], 409), '*' => Http::response(['ok' => true, 'result' => true])]);
    $this->artisan('telegram:poll')->expectsOutputToContain("Another program is already reading this bot's messages.")->assertFailed();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('telegram:poll')->assertFailed();
    expect(updateRequests())->toHaveCount(1);
});

it('says what is missing without a token', function () {
    config(['telegram.token' => '']);
    $this->artisan('telegram:poll')->expectsOutputToContain('TELEGRAM_BOT_TOKEN')->assertFailed();
    Http::assertNothingSent();
});

it('does not take a bot away from a server', function () {
    Http::fake(['*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://panel.example.com/x']]), '*' => Http::response(['ok' => true, 'result' => []])]);
    $this->artisan('telegram:poll', ['--times' => 1])->expectsOutputToContain('This bot is connected to a server. Use a test bot.')->assertFailed();
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/deleteWebhook'));

    $this->artisan('telegram:poll', ['--times' => 1, '--take-over' => true])->assertSuccessful();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deleteWebhook'));
});
