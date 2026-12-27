<?php

declare(strict_types=1);

use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Filament\Pages\TeamGroupPage;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\TelegramUpdate;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    fakeTelegram();
    $this->season = currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sister = linkedUser();
    $this->travel(1)->minutes();
    teamGroup($this->sister, $this->sameh);
    $this->travel(1)->minutes();
});

function groupStatus(): TeamGroupStatus
{
    return app(TeamGroupService::class)->get()->status;
}

function joins(int $who, ?int $addedBy = null): void
{
    receive(groupUpdate($addedBy ?? $who, '', ['new_chat_members' => [['id' => $who, 'is_bot' => false, 'first_name' => 'غريب فلان']]]));
}

it('pauses when a stranger joins, says so once, and continues when they have left (AC-66)', function () {
    joins(555);
    expect(groupStatus())->toBe(TeamGroupStatus::Paused)->and(groupTexts())->toHaveCount(1)->and(groupText())->toContain('توقفت')
        ->and(lastMessage($this->sister))->toContain('غير مستخدم')->and(TelegramUpdate::where('payload', 'like', '%غريب فلان%')->count())->toBe(0);
    Cache::put('telegram-members', 4);
    $before = OutboxMessage::count();
    $this->artisan('telegram:check-group')->assertSuccessful();
    joins(556);
    expect(OutboxMessage::count())->toBe($before);

    Cache::forget('telegram-members');
    $this->artisan('telegram:check-group')->assertSuccessful();
    expect(groupStatus())->toBe(TeamGroupStatus::Active)->and(groupText())->toContain('تعمل');
});

it('does not pause for a user of the system or the bot itself', function () {
    joins($this->sameh->telegramLink->telegram_user_id);
    joins((int) strtok(config('telegram.token'), ':'), $this->sister->telegramLink->telegram_user_id);
    expect(groupStatus())->toBe(TeamGroupStatus::Active);
});

it('pauses when there are more members than users, also when nobody was seen joining', function () {
    Cache::put('telegram-members', 4);
    $this->artisan('telegram:check-group')->assertSuccessful();
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
});

it('takes no operation and posts nothing while it is paused, and loses no notice', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000 كاش');
    $confirm = groupButtons()['تأكيد'];
    $card = lastInGroup();
    joins(555);
    $before = sentToGroup()->count();
    saysInGroup($this->sameh, 'سعيد علي 01212345678 دفع 700');
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, $confirm, $card);
    expect(groupNotice())->toBe('المجموعة متوقفة مؤقتًا.')->and(FinancialTransaction::count())->toBe(0)->and(OperationDraft::count())->toBe(1);
    separately(fn () => payAs($this->sister, customer('01012345678', 'منصور'), '300'));
    announce();
    expect(sentToGroup()->count())->toBe($before);

    $this->artisan('telegram:check-group');
    announce();
    expect(groupText())->toContain('منصور')->toContain('300 ج.م');
});

it('checks right after linking', function () {
    app(TeamGroupService::class)->unlink(actor());
    Cache::put('telegram-members', 9);
    teamGroup($this->sister);
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
});

it('tells the person who linked it when the bot was removed or Privacy Mode is on', function () {
    Cache::put('telegram-privacy', true);
    $this->artisan('telegram:check-group');
    $this->artisan('telegram:check-group');
    expect(lastMessage($this->sister))->toContain('/setprivacy')->and(OutboxMessage::where('chat_id', $this->sister->telegramLink->telegram_user_id)->where('payload->text', 'like', '%/setprivacy%')->count())->toBe(1)
        ->and(groupStatus())->toBe(TeamGroupStatus::Active);
    Cache::put('telegram-members-error', 'Forbidden: bot was kicked from the supergroup chat');
    $this->artisan('telegram:check-group');
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Unreachable)->and(OutboxMessage::where('chat_id', $this->sister->telegramLink->telegram_user_id)->where('payload->text', 'like', '%لا يستطيع البوت%')->count())->toBe(1);
});

it('keeps a notice that was refused because the bot was removed, and sends it when it is back', function () {
    Cache::put('telegram-refuses', ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked from the supergroup chat']);
    separately(fn () => payAs($this->sister, customer(), '300'));
    announce();
    $notice = lastInGroup();
    expect($notice->status)->toBe(OutboxStatus::Pending)->and(groupStatus())->toBe(TeamGroupStatus::Unreachable);

    Cache::forget('telegram-refuses');
    $this->artisan('telegram:check-group');
    expect($notice->fresh()->status)->toBe(OutboxStatus::Sent)->and(groupStatus())->toBe(TeamGroupStatus::Active);
});

it('changes nothing when Telegram cannot be reached', function () {
    Cache::put('telegram-members-error', 'Bad Gateway');
    $this->artisan('telegram:check-group')->assertSuccessful();
    expect(groupStatus())->toBe(TeamGroupStatus::Active);
});

it('follows the group when its id changes, with everything that was waiting', function (string $how) {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000 كاش');
    if ($how === 'service message') {
        receive(groupUpdate($this->sister->telegramLink->telegram_user_id, '', ['migrate_to_chat_id' => -100777]));
    } else {
        Cache::put('telegram-refuses', ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: group chat was upgraded to a supergroup chat', 'parameters' => ['migrate_to_chat_id' => -100777]]);
    }
    separately(fn () => payAs($this->sister, customer('01012345678', 'منصور'), '300'));
    announce();
    app()->call([new SendTelegramOutbox, 'handle']);
    announce();

    $inNew = OutboxMessage::where('chat_id', -100777)->get();
    expect(app(TeamGroupService::class)->get()->chat_id)->toBe(-100777)
        ->and($inNew->filter(fn ($m) => str_contains($m->payload['text'], 'منصور')))->toHaveCount(1)
        ->and($inNew->filter(fn ($m) => str_contains($m->payload['text'], 'لم تُحفظ بعد')))->toHaveCount(1) // the open card, again
        ->and($inNew->every(fn ($m) => $m->payload['chat_id'] === -100777 && $m->status === OutboxStatus::Sent))->toBeTrue();
})->with(['service message', 'failed send']);

it('reminds to remove a deactivated user from the group', function () {
    $this->actingAs($this->sister);
    livewire(ViewUser::class, ['record' => $this->sameh->id])->callAction('deactivate')->assertHasNoActionErrors();
    app(NotificationMailbox::class)->flush();
    expect(json_encode(app(NotificationMailbox::class)->pull(), JSON_UNESCAPED_UNICODE))->toContain('مجموعة تيليجرام');
});

it('can be checked from the panel', function () {
    $this->actingAs($this->sister);
    Cache::put('telegram-members', 9);
    livewire(TeamGroupPage::class)->callAction('check')->assertSee('متوقفة مؤقتًا');
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
});

it('does not show a stranger what was still waiting to be sent, and counts it as no fault of the system', function () {
    Cache::put('telegram-refuses', ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']);
    separately(fn () => payAs($this->sister, customer('01012345678', 'منصور'), '300'));
    announce();
    $notice = lastInGroup();
    Cache::forget('telegram-refuses');
    joins(555);
    $this->travel(30)->minutes();
    app()->call([new SendTelegramOutbox, 'handle']);
    expect($notice->fresh()->status)->toBe(OutboxStatus::Pending)->and(lastInGroup()->status)->toBe(OutboxStatus::Sent)->and(groupText())->toContain('توقفت')
        ->and($this->getJson('/health/core')->json('checks.telegram'))->toBe('ok');

    $this->artisan('telegram:check-group');
    app()->call([new SendTelegramOutbox, 'handle']);
    expect($notice->fresh()->status)->toBe(OutboxStatus::Sent);
});

it('stays paused while the stranger is there, also when a user is not in the group', function () {
    Cache::put('telegram-absent', [linkedUser()->telegramLink->telegram_user_id]);
    joins(555); // two users, the bot and the stranger
    Cache::put('telegram-members', 4);
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
    Cache::put('telegram-members', 3);
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Active);
    Cache::put('telegram-members', 4); // someone nobody saw joining
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
});

it('trusts a pause more than a question Telegram does not answer', function () {
    Cache::put('telegram-member-error', 'Bad Request: member list is inaccessible');
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Active);
    joins(555);
    $this->artisan('telegram:check-group');
    expect(groupStatus())->toBe(TeamGroupStatus::Paused);
});

it('never sends what was waiting to a group that is no longer the linked one', function (bool $isReplaced) {
    Cache::put('telegram-refuses', ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']);
    separately(fn () => payAs($this->sister, customer('01012345678', 'منصور'), '300'));
    announce();
    $notice = lastInGroup();
    joins(555);
    Cache::forget('telegram-refuses');
    $service = app(TeamGroupService::class);
    if ($isReplaced) {
        saysInGroup($this->sister, '/start '.$service->issueCode(actor()), chat: -100888);
    } else {
        $service->unlink(actor());
    }
    $this->travel(30)->minutes();
    $this->artisan('telegram:sweep');
    app()->call([new SendTelegramOutbox, 'handle']);
    expect($notice->fresh())->telegram_message_id->toBeNull()->status->toBe(OutboxStatus::Failed);
})->with(['replaced' => true, 'unlinked' => false]);

it('leaves the open cards of a replaced group alone and tells the new group what was saved', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000 كاش');
    $draft = OperationDraft::sole();
    $this->travel(1)->minutes();
    saysInGroup($this->sister, '/start '.app(TeamGroupService::class)->issueCode(actor()), chat: -100888);
    $before = OutboxMessage::where('chat_id', TEAM_CHAT)->count();
    $this->travel(1)->minutes();
    says($this->sister, "/start {$draft->reference}");
    taps($this->sister, 'تأكيد');
    announce();
    announce();
    expect(OutboxMessage::where('chat_id', TEAM_CHAT)->count())->toBe($before)
        ->and(OutboxMessage::where('chat_id', -100888)->get()->filter(fn ($m) => str_starts_with($m->payload['text'] ?? '', '✅')))->toHaveCount(1);
});

it('loses no message that was waiting when the id of the group changed', function () {
    Queue::fake([ProcessTelegramChat::class]);
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000 كاش');
    receive(groupUpdate($this->sister->telegramLink->telegram_user_id, '', ['migrate_to_chat_id' => -100777]));
    foreach ([$this->sister, $this->sameh] as $u) {
        app()->call([new ProcessTelegramChat($u->telegramLink->telegram_user_id), 'handle']);
    }
    expect(OperationDraft::count())->toBe(1)->and(OutboxMessage::where('chat_id', -100777)->get()->filter(fn ($m) => str_contains($m->payload['text'], 'لم تُحفظ بعد')))->toHaveCount(1);
});
