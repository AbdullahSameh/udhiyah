<?php

declare(strict_types=1);

use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Telegram\Group\GroupCard;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    fakeTelegram();
    currentSeason();
    account();
    teamGroup($this->u = linkedUser());
    saysInGroup($this->u, 'أحمد محمد 01112345678 دفع 5000 كاش');
    $this->draft = OperationDraft::sole();
});

it('keeps the newer text when a press and a refresh meet', function () {
    $this->draft->update(['version' => $this->draft->version + 1]);
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('telegram_group_cards')->where('draft_id', $this->draft->id)->lockForUpdate()->first();
    $before = OutboxMessage::count();
    withLockTimeout();
    announce();
    expect(OutboxMessage::where('dedupe_key', 'like', 'card:%')->count())->toBe(1)->and(GroupCard::sole()->shown)->not->toBe(GroupCard::stateOf($this->draft));
    $b->commit();

    announce();
    expect(OutboxMessage::count())->toBeGreaterThan($before)->and(GroupCard::sole()->shown)->toBe(GroupCard::stateOf($this->draft));
});

it('saves once when one user confirms in the group while another holds the operation in private', function () {
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('operation_drafts')->where('id', $this->draft->id)->lockForUpdate()->first();
    withLockTimeout();
    Queue::fake();
    $confirm = groupButtons()['تأكيد'];
    pressesInGroup($this->u->telegramLink->telegram_user_id, $confirm);
    app()->call([new ProcessTelegramChat($this->u->telegramLink->telegram_user_id), 'handle']);
    $waiting = TelegramUpdate::query()->orderByDesc('id')->first();
    expect($waiting)->status->toBe(UpdateStatus::Received)->attempts->toBe(1);
    $b->commit();

    post($this->draft); // the other one was faster
    app()->call([new ProcessTelegramChat($this->u->telegramLink->telegram_user_id), 'handle']);
    expect(FinancialTransaction::count())->toBe(1)->and(groupText())->toStartWith('✅');
});
