<?php

declare(strict_types=1);

use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

it('stores an update once, whatever Telegram repeats (AC-20)', function () {
    postUpdate(messageUpdate(7, 'السلام عليكم'))->assertOk()->assertContent('');
    postUpdate(messageUpdate(7, 'السلام عليكم'))->assertOk();

    expect(TelegramUpdate::sole())->status->toBe(UpdateStatus::Received)->kind->toBe('message')->telegram_user_id->toBe(1001)
        ->chat_id->toBe(1001)->bot_id->toBe(123456789)->payload->toHaveKey('message.text', 'السلام عليكم');
    Queue::assertPushedOn('telegram', ProcessTelegramChat::class);
    Queue::assertPushed(ProcessTelegramChat::class, 1);
});

it('refuses a wrong path, a wrong secret and a missing configuration', function () {
    $update = messageUpdate(7, 'x');
    postUpdate($update, path: 'other')->assertNotFound();
    postUpdate($update, secret: 'other')->assertForbidden();
    $this->postJson('/telegram/webhook/hook-path', $update)->assertForbidden();
    config(['telegram.webhook_secret' => '']);
    postUpdate($update, secret: '')->assertForbidden();
    config(['telegram.webhook_secret' => 'hook-secret', 'telegram.webhook_path' => '']);
    postUpdate($update, path: 'hook-path')->assertNotFound();

    expect(TelegramUpdate::count())->toBe(0);
});

it('stores a press with who pressed and where', function () {
    postUpdate(['update_id' => 8, 'callback_query' => ['id' => '55', 'from' => ['id' => 1001], 'data' => 'x', 'message' => ['message_id' => 3, 'chat' => ['id' => 1001, 'type' => 'private']]]])->assertOk();

    expect(TelegramUpdate::sole())->kind->toBe('callback_query')->telegram_user_id->toBe(1001)->chat_id->toBe(1001);
});

it('ignores what nobody sent and what the bot does not use, and keeps nothing of it', function (array $update) {
    postUpdate(['update_id' => 9, ...$update])->assertOk();

    expect(TelegramUpdate::sole())->status->toBe(UpdateStatus::Ignored)->payload->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'a channel post' => [['message' => ['message_id' => 1, 'chat' => ['id' => -5, 'type' => 'channel'], 'text' => 'x']]],
    'another kind' => [['my_chat_member' => ['from' => ['id' => 1001], 'chat' => ['id' => 1001]]]],
]);

it('answers 400 to something that is no update', function () {
    postUpdate(['message' => []])->assertBadRequest();
});
