<?php

declare(strict_types=1);

use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;

beforeEach(fn () => fakeTelegram());

it('welcomes the group with links to the private chat', function () {
    teamGroup($u = linkedUser());

    expect(app(TeamGroupService::class)->get())->status->toBe(TeamGroupStatus::Active)->chat_id->toBe(TEAM_CHAT)->title->toBe('فريق الأضاحي')->linked_by_user_id->toBe($u->id)
        ->and(sentToGroup())->toHaveCount(1)->and(lastInGroup()->payload['protect_content'])->toBeTrue()
        ->and(groupButtons())->toBe([
            'دفعة واردة' => 'https://t.me/udhiyah_test_bot?start=n-customer_payment',
            'حجز جديد' => 'https://t.me/udhiyah_test_bot?start=n-reservation',
            'العمليات المعلقة' => 'https://t.me/udhiyah_test_bot?start=pending',
        ]);

    saysInGroup($u, '/menu@udhiyah_test_bot');
    expect(sentToGroup())->toHaveCount(2)->and(groupButtons())->toHaveCount(3);
    saysInGroup($u, '/menu@another_bot');
    expect(sentToGroup())->toHaveCount(2);
});

it('links only for an active, linked user and only a group', function (Closure $try) {
    $code = app(TeamGroupService::class)->issueCode(actor());
    $try("/start@udhiyah_test_bot {$code}");

    expect(app(TeamGroupService::class)->get()->status)->toBe(TeamGroupStatus::Unlinked)
        ->and(OutboxMessage::where('chat_id', '<', 0)->count())->toBe(0);
})->with([
    'a stranger' => [fn (string $text) => receive(groupUpdate(555, $text))],
    'in private' => [fn (string $text) => says(linkedUser(), $text)],
    'a channel' => [fn (string $text) => receive(messageUpdate(nextUpdateId(), $text, linkedUser()->telegramLink->telegram_user_id, [], ['id' => -5, 'type' => 'channel']))],
    'a wrong code' => [fn () => saysInGroup(linkedUser(), '/start@udhiyah_test_bot WRONGONE')],
]);

it('speaks the language of the group, not of the user', function () {
    $u = linkedUser('en');
    teamGroup($u);
    expect(lastInGroup()->payload['text'])->toMatch('/\p{Arabic}/u');

    app(TeamGroupService::class)->updateSettings(actor(), 'en', '22:00', 4);
    saysInGroup($u, '/menu');
    expect(lastInGroup()->payload['text'])->not->toMatch('/\p{Arabic}/u');
});

it('keeps the message that linked the group without its code', function () {
    teamGroup(linkedUser());
    expect(TelegramUpdate::sole())->status->toBe(UpdateStatus::Processed)->payload->toBeNull();
});
