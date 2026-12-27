<?php

declare(strict_types=1);

use App\Monitoring\AlertKind;
use App\Monitoring\ErrorCounter;
use App\Monitoring\SystemAlert;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    fakeWorkers();
    fakeDisk(50);
});

function monitor(int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        test()->artisan('app:monitor')->assertSuccessful();
    }
}

/** @return list<string> */
function openAlerts(): array
{
    return SystemAlert::query()->whereNull('closed_at')->orderBy('kind')->pluck('kind')->map(fn (AlertKind $k) => $k->value)->all();
}

it('finds nothing wrong in a healthy system', function () {
    monitor(3);
    expect(SystemAlert::count())->toBe(0);
});

it('opens and closes each kind', function (AlertKind $kind, Closure $break, Closure $repair, int $checks = 1) {
    if ($checks > 1) {
        $break();
        monitor($checks - 1);
        expect(openAlerts())->toBe([]);
    }
    $break();
    monitor();
    expect(openAlerts())->toBe([$kind->value]);
    $repair();
    monitor();
    expect(openAlerts())->toBe([]);
})->with([
    'workers' => [AlertKind::Workers, fn () => fakeWorkers(false), fn () => fakeWorkers(), 3],
    'telegram' => [AlertKind::Telegram, fn () => TelegramUpdate::query()->insertOrIgnore(['bot_id' => 1, 'update_id' => 1, 'kind' => 'message', 'status' => 'received', 'received_at' => now()->subMinutes(6)]),
        fn () => TelegramUpdate::query()->update(['status' => UpdateStatus::Processed]), 3],
    'failed update' => [AlertKind::FailedUpdates, fn () => TelegramUpdate::query()->insert(['bot_id' => 1, 'update_id' => 1, 'kind' => 'message', 'status' => 'failed', 'received_at' => now()]), fn () => test()->travel(61)->minutes()],
    'failed message' => [AlertKind::FailedMessages, function () {
        app(TelegramOutbox::class)->send(1001, new Message('x'), 'x')->update(['status' => OutboxStatus::Failed]);
    }, fn () => test()->travel(61)->minutes()],
    'errors' => [AlertKind::Errors, fn () => app(ErrorCounter::class)->add(), fn () => test()->travel(61)->minutes()],
    'few gigabytes' => [AlertKind::Disk, fn () => fakeDisk(4, 20), fn () => fakeDisk(6, 20)],
    'few percent' => [AlertKind::Disk, fn () => fakeDisk(9, 100), fn () => fakeDisk(11, 100)],
]);

it('sends its alert itself while the workers are down', function () {
    $me = linkedUser();
    fakeTelegram();
    fakeWorkers(false);
    monitor(3);
    expect(lastOutbox($me)->status)->toBe(OutboxStatus::Sent);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === $me->telegramLink->telegram_user_id);
});

it('tells only the cause when stopped workers make messages wait (AC-70)', function () {
    fakeTelegram();
    app(UpdateStore::class)->store(messageUpdate(1, 'hello'));
    $this->travel(6)->minutes();
    fakeWorkers(false);
    monitor(4);
    expect(openAlerts())->toBe(['workers']);
});

it('watches the webhook of the live bot', function (array $info, bool $isWrong) {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://panel.example.com']);
    $this->travelTo(now()->setTime(10, 5));
    Http::fake(['*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://panel.example.com/telegram/webhook/hook-path', 'pending_update_count' => 0, ...$info,
        ...(isset($info['minutes_ago']) ? ['last_error_date' => now()->subMinutes($info['minutes_ago'])->timestamp] : [])]])]);
    monitor();
    expect(openAlerts())->toBe($isWrong ? ['webhook'] : []);
})->with([
    'fine' => [[], false],
    'taken by a computer' => [['url' => ''], true],
    'elsewhere' => [['url' => 'https://other.example.com'], true],
    'many waiting' => [['pending_update_count' => 21], true],
    'error now' => [['pending_update_count' => 1, 'minutes_ago' => 5], true],
    'error of a release, all delivered since' => [['minutes_ago' => 5], false],
    'old error' => [['pending_update_count' => 1, 'minutes_ago' => 11], false],
]);

it('says nothing about the webhook when Telegram does not answer, in development or between the checks', function () {
    Http::fake(['*' => Http::response('', 502)]);
    $this->travelTo(now()->setTime(10, 5));
    monitor();
    Http::assertNothingSent();

    app()->detectEnvironment(fn () => 'production');
    monitor();
    expect(openAlerts())->toBe([]);
    $this->travelTo(now()->setTime(10, 6));
    monitor();
    Http::assertSentCount(1);
});

it('still checks the rest when one check breaks', function () {
    app()->bind(ErrorCounter::class, fn () => throw new RuntimeException('boom'));
    fakeDisk(1);
    $this->artisan('app:monitor');
    expect(openAlerts())->toBe(['disk']);
});

it('runs every minute', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $e) => str_contains((string) $e->command, 'app:monitor'));
    expect($event->expression)->toBe('* * * * *');
});
