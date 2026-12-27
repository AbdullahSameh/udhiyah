<?php

declare(strict_types=1);

use App\Domain\Users\UserService;
use App\Monitoring\AlertKind;
use App\Monitoring\Alerts;
use App\Monitoring\ErrorCounter;
use App\Monitoring\SystemAlert;
use App\Support\Exceptions\InvalidValue;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramRequestFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(fn () => Queue::fake());

function check(bool $isWrong, int $count = 0): void
{
    app(Alerts::class)->report(AlertKind::Telegram, $isWrong, $count);
}

it('tells once, daily, and when it is over (AC-70)', function () {
    $me = linkedUser();
    linkTeamGroup($me);
    $before = OutboxMessage::count();

    check(true);
    check(true);
    expect(OutboxMessage::count() - $before)->toBe(1)->and(lastMessage($me))->toStartWith('⚠️');
    $this->travel(25)->hours();
    check(true);
    check(true);
    expect(OutboxMessage::count() - $before)->toBe(2);
    check(false);
    check(false);
    expect(OutboxMessage::count() - $before)->toBe(3)->and(lastMessage($me))->toStartWith('✅')
        ->and(SystemAlert::sole()->closed_at)->not->toBeNull()
        ->and(sentToGroup())->toBeEmpty();
});

it('stays quiet when a problem comes and goes, but not when it stays', function () {
    $me = linkedUser();
    check(true);
    check(false);
    $this->travel(10)->minutes();
    check(true);
    check(false);
    expect(OutboxMessage::count())->toBe(2)->and(SystemAlert::count())->toBe(1);

    $this->travel(10)->minutes();
    check(true);
    $this->travel(31)->minutes();
    check(true);
    check(true);
    expect(OutboxMessage::count())->toBe(3)->and(lastMessage($me))->toStartWith('⚠️');
    check(false);
    expect(OutboxMessage::count())->toBe(4);

    $this->travel(2)->hours();
    check(true);
    expect(OutboxMessage::count())->toBe(5)->and(SystemAlert::count())->toBe(2);
});

it('finds another person when the linker is inactive, and writes in their language', function () {
    [$linker, $other] = [linkedUser(), linkedUser('en')];
    linkTeamGroup($linker);
    app(UserService::class)->setActive(actor($other), $linker, false);
    check(true);
    expect(lastMessage($other))->toContain('bot')->not->toMatch('/\p{Arabic}/u');
});

it('keeps the alert when nobody is linked', function () {
    check(true, 3);
    expect(SystemAlert::sole())->count->toBe(3)->closed_at->toBeNull()->and(OutboxMessage::count())->toBe(0);
});

it('tells about an open problem as soon as somebody is linked', function () {
    check(true);
    $me = linkedUser();
    $before = OutboxMessage::count();
    check(true);
    check(true);
    expect(OutboxMessage::count() - $before)->toBe(1)->and(lastMessage($me))->toStartWith('⚠️');
});

it('has a text for every kind in both languages', function (AlertKind $kind) {
    $me = linkedUser();
    app(Alerts::class)->report($kind, true, 7);
    expect(lastMessage($me))->toMatch('/\p{Arabic}/u')->not->toContain(':count');
})->with(AlertKind::cases());

it('counts a crash but not a refused entry or a short break of the network', function () {
    Route::get('/_crash', fn () => throw new RuntimeException('boom'));
    $this->get('/_crash')->assertStatus(500);
    $this->get('/_nowhere')->assertNotFound();
    report(InvalidValue::email('x'));
    report(new TelegramRequestFailed(0, 'no connection'));
    expect(app(ErrorCounter::class)->recent())->toBe(1);

    $this->travel(61)->minutes();
    expect(app(ErrorCounter::class)->recent())->toBe(0);
});

it('keeps working when counting fails', function () {
    Route::get('/_crash', fn () => throw new RuntimeException('boom'));
    Cache::shouldReceive('get')->andThrow(new RedisException('gone'));
    Cache::shouldReceive('put')->andThrow(new RedisException('gone'));
    $this->get('/_crash')->assertStatus(500);
    app(ErrorCounter::class)->add();
});
