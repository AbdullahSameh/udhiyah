<?php

declare(strict_types=1);

use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

function storeUpdate(array $update): void
{
    app(UpdateStore::class)->store($update);
}

function processChat(int $telegramUserId = 1001): void
{
    app()->call([new ProcessTelegramChat($telegramUserId), 'handle']);
}

it('handles the messages of one user in the order they were sent', function () {
    $handled = [];
    handleWith(function (TelegramUpdate $u) use (&$handled) {
        $handled[] = $u->update_id;
    });
    storeUpdate(messageUpdate(9, 'ثانية'));
    storeUpdate(messageUpdate(8, 'أولى'));
    storeUpdate(messageUpdate(10, 'شخص آخر', from: 2002));

    processChat();
    processChat();

    expect($handled)->toBe([8, 9])->and(TelegramUpdate::where('update_id', 8)->sole())->status->toBe(UpdateStatus::Processed)->processed_at->not->toBeNull()
        ->and(TelegramUpdate::where('update_id', 10)->sole()->status)->toBe(UpdateStatus::Received);
});

it('rolls back and tries again, then gives up and goes on', function () {
    handleWith(function (TelegramUpdate $u) {
        DB::table('system_heartbeats')->insert(['name' => "u{$u->update_id}", 'beat_at' => now()]);
        $u->update_id !== 8 || throw new LogicException('01112345678');
    });
    storeUpdate(messageUpdate(8, 'أ'));
    storeUpdate(messageUpdate(9, 'ب'));
    $first = fn () => TelegramUpdate::where('update_id', 8)->sole();

    processChat();
    expect($first())->status->toBe(UpdateStatus::Received)->attempts->toBe(1)->last_error->toBe('LogicException')
        ->and(DB::table('system_heartbeats')->count())->toBe(0);
    processChat();
    processChat();

    expect($first())->status->toBe(UpdateStatus::Failed)->attempts->toBe(3)
        ->and(TelegramUpdate::where('update_id', 9)->sole()->status)->toBe(UpdateStatus::Processed)
        ->and(DB::table('system_heartbeats')->pluck('name')->all())->toBe(['u9']);
});

it('picks up an update whose job was lost (AC-33)', function () {
    storeUpdate(messageUpdate(8, 'أ'));
    Queue::fake();
    $this->artisan('telegram:sweep')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travel(61)->seconds();
    $this->artisan('telegram:sweep');

    Queue::assertPushed(ProcessTelegramChat::class, fn ($job) => $job->telegramUserId === 1001);
    expect(collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'telegram:sweep'))->sole()->expression)->toBe('* * * * *');
});

it('has one process for messages and one for answers, everywhere', function (string $environment) {
    $supervisors = array_replace_recursive(config('horizon.defaults'), config("horizon.environments.{$environment}"));

    expect($supervisors['supervisor-telegram'])->toMatchArray(['queue' => ['telegram'], 'minProcesses' => 1, 'maxProcesses' => 1])
        ->and($supervisors['supervisor-outbox'])->toMatchArray(['queue' => ['outbox'], 'minProcesses' => 1, 'maxProcesses' => 1]);
})->with(['production', 'local']);

it('looks for new messages and answers several times a second', function (string $environment) {
    $supervisors = array_replace_recursive(config('horizon.defaults'), config("horizon.environments.{$environment}"));
    expect($supervisors['supervisor-telegram']['sleep'] ?? 3)->toBeLessThanOrEqual(0.25)
        ->and($supervisors['supervisor-outbox']['sleep'] ?? 3)->toBeLessThanOrEqual(0.25);
})->with(['local', 'production']);
