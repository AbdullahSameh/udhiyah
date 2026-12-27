<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\OperationDraft;
use App\Models\User;
use App\Telegram\Group\GroupInbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    fakeTelegram();
    currentSeason();
});

it('keeps nothing of what is said in the group (AC-63)', function (Closure $says) {
    teamGroup($u = linkedUser());
    $before = OutboxMessage::count();
    $says($u);

    expect(TelegramUpdate::query()->orderByDesc('id')->first())->payload->toBeNull()->telegram_user_id->toBeNull()->status->toBe(UpdateStatus::Ignored)
        ->and(OutboxMessage::count())->toBe($before)->and(OperationDraft::count())->toBe(0)
        ->and(AuditLog::where('action', 'telegram.refused')->count())->toBe(0);
})->with([
    'talk' => [fn (User $u) => saysInGroup($u, 'صباح الخير يا جماعة')],
    'a voice note' => [fn (User $u) => saysInGroup($u, '', ['voice' => ['file_id' => 'v1', 'duration' => 3]])],
    'a sticker' => [fn (User $u) => saysInGroup($u, '', ['sticker' => ['file_id' => 's1']])],
    'a stranger' => [fn () => receive(groupUpdate(555, 'أحمد محمد 01112345678 دفع 5000'))],
    'a photo of a stranger' => [fn () => receive(groupUpdate(555, '', ['photo' => [['file_id' => 'p1']], 'caption' => 'أحمد دفع 5000']))],
    'another command' => [fn (User $u) => saysInGroup($u, '/reports')],
    'a changed message' => [fn (User $u) => receive(['update_id' => nextUpdateId(), 'edited_message' => groupUpdate($u->telegramLink->telegram_user_id, 'صباح النور')['message']])],
    'another group' => [fn (User $u) => saysInGroup($u, 'أحمد محمد 01112345678 دفع 5000', chat: -777)],
]);

it('keeps a message when it could not decide what it is', function () {
    teamGroup($u = linkedUser());
    app()->instance(GroupInbox::class, new class extends GroupInbox
    {
        public function __construct() {}

        public function meaning(TelegramUpdate $update): never
        {
            throw new RuntimeException('down');
        }
    });
    Queue::fake();
    saysInGroup($u, 'أحمد محمد 01112345678 دفع 5000');

    expect(TelegramUpdate::query()->orderByDesc('id')->first())->status->toBe(UpdateStatus::Received)->payload->not->toBeNull();
});
