<?php

declare(strict_types=1);

use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('sends only after the commit, and nothing for a transaction that was rolled back', function () {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $say = function (string $key): void {
        app(TelegramOutbox::class)->send(1001, new Message('x'), $key);
        Http::assertNothingSent();
    };

    expect(fn () => DB::transaction(function () use ($say) {
        $say('k1');
        throw new RuntimeException('undo');
    }))->toThrow(RuntimeException::class, 'undo')->and(OutboxMessage::count())->toBe(0);
    Http::assertNothingSent();

    DB::transaction(fn () => $say('k2'));
    Http::assertSentCount(1);
});
