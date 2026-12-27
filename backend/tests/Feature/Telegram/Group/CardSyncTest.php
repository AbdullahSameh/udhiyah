<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Telegram\Group\AnnouncedOperation;
use App\Telegram\Group\GroupCard;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;

beforeEach(function () {
    fakeTelegram();
    $this->season = currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sister = linkedUser();
    $this->sameh->update(['name' => 'سامح']);
    $this->sister->update(['name' => 'منى']);
    $this->travel(1)->minutes();
    teamGroup($this->sameh, $this->sister);
    $this->travel(1)->minutes();
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 50000 كاش');
    $this->draft = OperationDraft::sole();
    $this->card = lastInGroup();
});

it('shows on the card what someone changed in private', function () {
    says($this->sister, "/start {$this->draft->reference}");
    taps($this->sister, 'تعديل');
    taps($this->sister, 'المبلغ');
    says($this->sister, '5000');
    announce();
    expect(groupText())->toContain('5,000 ج.م')->toContain('لم تُحفظ بعد')->and(lastInGroup()->payload['message_id'])->toBe($this->card->telegram_message_id)->and(sentToGroup())->toHaveCount(2);
    $before = OutboxMessage::count();
    announce();
    expect(OutboxMessage::count())->toBe($before);
    tapsInGroup($this->sameh, 'تأكيد');
    expect(FinancialTransaction::sole()->amount->piasters)->toBe(500_000)->and(groupText())->toContain('كتبها: سامح')->toContain('غيّرها: منى')->toContain('أكّدها: سامح');
});

it('turns the card into the notice when it is confirmed elsewhere, without a second message', function (string $where) {
    if ($where === 'private') {
        says($this->sister, "/start {$this->draft->reference}");
        taps($this->sister, 'تأكيد');
    } else {
        separately(fn () => post($this->draft, ActorContext::panel($this->sister)));
    }
    announce();
    announce();

    expect(sentToGroup())->toHaveCount(2)->and(groupText())->toStartWith('✅')->toContain('منى')->and(lastInGroup()->payload['message_id'])->toBe($this->card->telegram_message_id)
        ->and(AnnouncedOperation::where('outbox_id', $this->card->id)->count())->toBe(1);
})->with(['private', 'panel']);

it('shows that it was cancelled elsewhere', function () {
    app(DraftService::class)->cancel(ActorContext::telegram($this->sister), $this->draft, $this->draft->version);
    announce();
    expect(groupText())->toContain('ألغاها منى')->and(groupButtons())->toBe([]);
});

it('answers the card with a later correction', function () {
    tapsInGroup($this->sameh, 'تأكيد');
    $tx = FinancialTransaction::sole();
    separately(fn () => app(CorrectionService::class)->correct(ActorContext::panel($this->sister), $tx,
        new CustomerPaymentData($this->season, Customer::sole(), new Movement(egp('5,000'), account(), PaymentMethod::Cash, BusinessDate::today()), []), 'صفر زيادة', 'fix'));
    announce();
    expect(groupText())->toContain('من 50,000 ج.م إلى 5,000 ج.م')->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe($this->card->telegram_message_id);
});

it('waits for a card that Telegram has not confirmed yet', function () {
    OutboxMessage::query()->whereKey($this->card->id)->update(['telegram_message_id' => null]);
    separately(fn () => post($this->draft, ActorContext::panel($this->sister)));
    $before = OutboxMessage::count();
    announce();
    expect(OutboxMessage::count())->toBe($before);
    OutboxMessage::query()->whereKey($this->card->id)->update(['telegram_message_id' => 77]);
    announce();
    expect(groupText())->toStartWith('✅')->and(lastInGroup()->payload['message_id'])->toBe(77)->and(sentToGroup())->toHaveCount(2);
});

it('takes the buttons off an old message as soon as Telegram has confirmed it', function () {
    OutboxMessage::query()->whereKey($this->card->id)->update(['telegram_message_id' => null]);
    $card = GroupCard::sole();
    sendsPhotoInGroup($this->sameh, jpeg());
    OutboxMessage::query()->whereKey($this->card->id)->update(['telegram_message_id' => 78]);
    expect(OutboxMessage::where('payload->message_id', 78)->count())->toBe(0);
    announce();
    expect(OutboxMessage::where('payload->message_id', 78)->sole()->payload)->not->toHaveKey('reply_markup')->and($card->fresh()->data)->not->toHaveKey('shrink');
});

it('stops following a card that is finished', function () {
    tapsInGroup($this->sameh, 'تأكيد');
    $before = OutboxMessage::count();
    announce();
    expect(OutboxMessage::count())->toBe($before)->and($this->draft->fresh()->state)->toBe(DraftState::Posted);
});

it('never leaves "not saved yet" on a card that was confirmed before Telegram had confirmed it', function (bool $isKnownByPress) {
    $row = fn () => OutboxMessage::query()->whereKey($this->card->id);
    $number = $this->card->telegram_message_id;
    $row()->update(['telegram_message_id' => null, 'status' => 'pending', 'next_attempt_at' => now()->addHour()]);
    if (! $isKnownByPress) {
        says($this->sister, "/start {$this->draft->reference}");
        taps($this->sister, 'تأكيد');
        announce();
        expect(AnnouncedOperation::whereNotNull('outbox_id')->count())->toBe(0);
        $row()->update(['next_attempt_at' => now()]);
        app()->call([new SendTelegramOutbox, 'handle']);
        $number = $row()->value('telegram_message_id');
        announce();
    } else {
        pressesInGroup($this->sameh->telegramLink->telegram_user_id, collect($this->card->payload['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('text', 'تأكيد')['callback_data'],
            new OutboxMessage(['payload' => ['message_id' => $number]]));
        expect($row()->first())->status->toBe(OutboxStatus::Sent)->telegram_message_id->toBe($number); // not sent a second time
    }
    expect(FinancialTransaction::count())->toBe(1)->and(groupText())->toStartWith('✅')->and(lastInGroup()->payload['message_id'])->toBe($number)
        ->and(sentToGroup())->toHaveCount(2)->and(AnnouncedOperation::whereNotNull('outbox_id')->count())->toBe(1);
})->with(['pressed on the card' => true, 'confirmed in private' => false]);

it('tells of an operation whose card never arrived like of any other', function () {
    OutboxMessage::query()->whereKey($this->card->id)->update(['telegram_message_id' => null, 'status' => 'failed']);
    announce();
    expect(sentToGroup())->toHaveCount(2);
    separately(fn () => post($this->draft, ActorContext::panel($this->sister)));
    announce();
    announce();
    expect(sentToGroup())->toHaveCount(3)->and(groupText())->toStartWith('✅');
});
