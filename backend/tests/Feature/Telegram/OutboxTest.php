<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftService;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramOutbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
});

function outbox(): TelegramOutbox
{
    return app(TelegramOutbox::class);
}

function sendOutbox(): void
{
    app()->call([new SendTelegramOutbox, 'handle']);
}

function sentOk(int $id = 77): array
{
    return ['ok' => true, 'result' => ['message_id' => $id]];
}

/** @return list<string> the methods that were called, in order */
function calledMethods(): array
{
    return Http::recorded()->map(fn (array $pair) => basename($pair[0]->url()))->values()->all();
}

it('sends a message with its buttons as plain text', function () {
    Http::fake(['*' => Http::response(sentOk())]);
    outbox()->send(1001, new Message('مرحبا <b>', [[new Button('نعم', '1|s|m|0|0')]]), 'k1');
    Queue::assertPushedOn('outbox', SendTelegramOutbox::class);

    sendOutbox();

    expect(OutboxMessage::sole())->status->toBe(OutboxStatus::Sent)->telegram_message_id->toBe(77)->sent_at->not->toBeNull();
    Http::assertSent(fn (Request $r) => basename($r->url()) === 'sendMessage' && $r['chat_id'] === 1001 && $r['text'] === 'مرحبا <b>'
        && ! isset($r['parse_mode']) && $r['reply_markup'] === ['inline_keyboard' => [[['text' => 'نعم', 'callback_data' => '1|s|m|0|0']]]]);
});

it('edits a message and answers a press', function () {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    outbox()->edit(1001, 5, new Message('جديد'), 'k1');
    outbox()->answer(1001, '99', 'قديمة', 'k2');
    sendOutbox();

    expect(calledMethods())->toBe(['editMessageText', 'answerCallbackQuery'])->and(OutboxMessage::where('status', 'sent')->count())->toBe(2);
    Http::assertSent(fn (Request $r) => ($r['message_id'] ?? null) === 5 && $r['text'] === 'جديد');
    Http::assertSent(fn (Request $r) => ($r['callback_query_id'] ?? null) === '99' && $r['text'] === 'قديمة');
});

it('waits as long as Telegram asks, and keeps the order of the chat', function () {
    Http::fake(['*' => Http::sequence()
        ->push(['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 9]], 429)
        ->push(sentOk(1))->push(sentOk(2))->push(sentOk(3))]);
    outbox()->send(1001, new Message('أولى'), 'k1');
    outbox()->send(1001, new Message('ثانية'), 'k2');
    outbox()->send(2002, new Message('شخص آخر'), 'k3');
    sendOutbox();

    expect(OutboxMessage::orderBy('id')->pluck('status')->all())->toBe([OutboxStatus::Pending, OutboxStatus::Pending, OutboxStatus::Sent])
        ->and(OutboxMessage::firstWhere('dedupe_key', 'k1'))->attempts->toBe(1)->next_attempt_at->toEqual(now()->addSeconds(9)->toImmutable());
    $this->travel(10)->seconds();
    sendOutbox();
    expect(Http::recorded()->map(fn ($p) => $p[0]['text'])->values()->all())->toBe(['أولى', 'شخص آخر', 'أولى', 'ثانية']);
});

it('tries again after 5 s, 30 s, 2 min, 10 min, then hourly, and gives up after 24 hours', function (Closure $answer) {
    Http::fake(fn () => $answer());
    outbox()->send(1001, new Message('x'), 'k1');
    $waits = [];
    while (($row = OutboxMessage::sole())->status === OutboxStatus::Pending) {
        sendOutbox();
        $next = OutboxMessage::sole();
        $waits[] = (int) now()->diffInSeconds($next->next_attempt_at);
        $next->status !== OutboxStatus::Pending || $this->travelTo($next->next_attempt_at);
    }

    expect(array_slice($waits, 0, 6))->toBe([5, 30, 120, 600, 3600, 3600])->and($row->status)->toBe(OutboxStatus::Failed)
        ->and((int) $row->created_at->diffInHours(now()))->toBe(24)->and($row->last_error)->not->toContain(config('telegram.token'));
})->with([
    'no network' => [fn () => throw new ConnectionException('gone')],
    'a server error' => [fn () => Http::response('', 502)],
]);

it('takes an unchanged message as sent', function () {
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'Bad Request: message is not modified: x'], 400)]);
    outbox()->edit(1001, 5, new Message('x'), 'k1');
    sendOutbox();
    expect(OutboxMessage::sole()->status)->toBe(OutboxStatus::Sent);
});

it('sends a new message when the old one cannot be edited', function (string $why) {
    Http::fake(['*/editMessageText' => Http::response(['ok' => false, 'description' => "Bad Request: {$why}"], 400), '*/sendMessage' => Http::response(sentOk(8))]);
    outbox()->edit(1001, 5, new Message('x'), 'k1');
    sendOutbox();
    expect(calledMethods())->toBe(['editMessageText', 'sendMessage'])->and(OutboxMessage::sole())->status->toBe(OutboxStatus::Sent)->telegram_message_id->toBe(8);
})->with(['message to edit not found', "message can't be edited"]);

it('does not try again when Telegram refuses', function (int $status, string $why) {
    Http::fake(['*' => Http::response(['ok' => false, 'description' => $why], $status)]);
    outbox()->send(1001, new Message('x'), 'k1');
    sendOutbox();
    $this->travel(1)->days();
    sendOutbox();
    expect(OutboxMessage::sole())->status->toBe(OutboxStatus::Failed)->attempts->toBe(1);
    Http::assertSentCount(1);
})->with([[403, 'Forbidden: bot was blocked by the user'], [400, 'Bad Request: query is too old']]);

it('sends the answer after a restart, without doing the operation again (AC-33)', function () {
    Http::fake(['*' => Http::response(sentOk())]);
    outbox()->send(1001, new Message('x'), 'k1');
    $this->travel(61)->seconds();
    $this->artisan('telegram:sweep');
    Queue::assertPushed(SendTelegramOutbox::class);

    sendOutbox();
    sendOutbox();
    Http::assertSentCount(1);
});

it('never sends one key twice', function () {
    Http::fake(['*' => Http::response(sentOk())]);
    outbox()->send(1001, new Message('x'), 'k1');
    outbox()->send(1001, new Message('x'), 'k1');
    sendOutbox();
    Http::assertSentCount(1);
});

it('does not send what another worker is sending', function () {
    outbox()->send(1001, new Message('x'), 'k1');
    Http::fake(function () {
        sendOutbox();   // a second worker looks while the first waits for Telegram

        return Http::response(sentOk());
    });
    sendOutbox();
    Http::assertSentCount(1);
});

it('cuts a text that is too long at the end of a line', function () {
    $message = new Message(implode("\n", array_fill(0, 500, 'سطر من عشرة')));
    expect(mb_strlen($message->text))->toBeLessThanOrEqual(4096)->toBeGreaterThan(4000)
        ->and($message->text)->toEndWith("سطر من عشرة\n…")
        ->and((new Message('قصير'))->text)->toBe('قصير');
});

it('writes a silent, protected reply that belongs to a draft', function () {
    $draft = app(DraftService::class)->open(actor(), null, sourceText: 'x');
    $message = new Message('نص', [[Button::link('افتح', 'https://t.me/x?start=TX-0001')]]);

    $row = outbox()->send(-1001, $message, 'k1', new SendOptions(silent: true, protected: true, replyTo: 7, draftId: $draft->id));

    expect($row->draft_id)->toBe($draft->id)->and($row->payload)->toMatchArray([
        'disable_notification' => true, 'protect_content' => true, 'reply_parameters' => ['message_id' => 7, 'allow_sending_without_reply' => true],
        'reply_markup' => ['inline_keyboard' => [[['text' => 'افتح', 'url' => 'https://t.me/x?start=TX-0001']]]],
    ])->and(outbox()->send(-1001, new Message('آخر'), 'k1')->id)->toBe($row->id)->and(OutboxMessage::count())->toBe(1);
});

it('lets everything that points to a message follow it when it had to be sent again', function () {
    Http::fake(['*/editMessageText' => Http::response(['ok' => false, 'description' => 'Bad Request: message to edit not found'], 400),
        '*/sendMessage' => Http::sequence()->push(sentOk(5))->push(sentOk(9))]);
    $sent = outbox()->send(1001, new Message('one'), 'k1');
    sendOutbox();
    outbox()->edit(1001, 5, new Message('two'), 'k2');
    sendOutbox();

    expect($sent->fresh()->telegram_message_id)->toBe(9);
});

it('keeps a message in a group protected when it has to be sent again', function () {
    linkTeamGroup(user());
    Http::fake(['*/editMessageText' => Http::response(['ok' => false, 'description' => 'Bad Request: message to edit not found'], 400), '*/sendMessage' => Http::response(sentOk(9))]);
    outbox()->edit(TEAM_CHAT, 5, new Message('two'), 'k2');
    sendOutbox();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['protect_content'] === true);
});
