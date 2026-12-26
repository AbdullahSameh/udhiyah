<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Users\TelegramLinkService;
use App\Domain\Users\UserService;
use App\Telegram\Conversation\AccessGate;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;

beforeEach(fn () => fakeTelegram());

it('answers a stranger once an hour and keeps nothing they wrote (AC-32)', function () {
    strangerSays(555, 'أحمد 01112345678 دفع 5000');
    strangerSays(555, 'مرحبا');

    expect(OutboxMessage::sole()->payload['text'])->toBe('هذا البوت خاص. اطلب رابط الربط من لوحة التحكم.')
        ->and(TelegramUpdate::pluck('payload')->filter()->all())->toBe([])
        ->and(TelegramUpdate::pluck('status')->unique()->all())->toBe([UpdateStatus::Ignored])
        ->and(AuditLog::where('action', 'telegram.refused')->sole())->entity_id->toBe(555)->after->toBeNull()
        ->and(Customer::count())->toBe(0);

    $this->travel(61)->minutes();
    strangerSays(555, 'مرحبا');
    expect(OutboxMessage::count())->toBe(2)->and(AuditLog::where('action', 'telegram.refused')->count())->toBe(1);
});

it('never answers in a group, even to a linked user', function () {
    $u = linkedUser();
    $id = $u->telegramLink->telegram_user_id;
    foreach ([['id' => -100, 'type' => 'group'], ['id' => -100, 'type' => 'supergroup'], ['id' => 777, 'type' => 'private']] as $chat) {
        receive(messageUpdate(nextUpdateId(), '/menu', $id, chat: $chat));
    }

    expect(OutboxMessage::count())->toBe(0)->and(TelegramUpdate::pluck('payload')->filter()->all())->toBe([])
        ->and(TelegramUpdate::where('status', UpdateStatus::Ignored)->count())->toBe(3);
});

it('links with /start and the code from the panel', function () {
    $u = user();
    $code = app(TelegramLinkService::class)->issueCode(actor(), $u);

    strangerSays(555, "/start {$code}");

    expect($u->fresh()->telegramLink)->telegram_user_id->toBe(555)->telegram_name->toBe('سامح')
        ->and(TelegramUpdate::sole()->status)->toBe(UpdateStatus::Processed);
});

it('allows five wrong codes an hour', function () {
    $code = app(TelegramLinkService::class)->issueCode(actor(), user());
    foreach (range(1, 5) as $i) {
        strangerSays(555, '/start WRONG'.$i);
    }
    strangerSays(555, "/start {$code}");
    expect(app(TelegramLinkService::class)->userFor(555))->toBeNull();

    $this->travel(14)->minutes();
    strangerSays(556, "/start {$code}");
    expect(app(TelegramLinkService::class)->userFor(556))->not->toBeNull();
});

it('stops for a deactivated or unlinked user at the next message or press (AC-32)', function (Closure $stop) {
    $u = linkedUser();
    $id = $u->telegramLink->telegram_user_id;
    $message = new TelegramUpdate(['kind' => 'message', 'telegram_user_id' => $id, 'payload' => messageUpdate(1, 'x', $id), 'status' => UpdateStatus::Received]);
    expect(app(AccessGate::class)->check($message)?->id)->toBe($u->id);
    $stop($u);

    receive(messageUpdate(nextUpdateId(), 'أحمد 01112345678 دفع 5000', $id));
    receive(['update_id' => nextUpdateId(), 'callback_query' => ['id' => '1', 'from' => ['id' => $id], 'data' => '1|s|menu|0|0', 'message' => ['message_id' => 1, 'chat' => ['id' => $id, 'type' => 'private']]]]);

    expect(TelegramUpdate::pluck('status')->unique()->all())->toBe([UpdateStatus::Ignored])->and(TelegramUpdate::pluck('payload')->filter()->all())->toBe([]);
})->with([
    'deactivated' => [fn ($u) => app(UserService::class)->setActive(actor(), $u, false)],
    'unlinked' => [fn ($u) => app(TelegramLinkService::class)->unlink(actor(), $u)],
]);
