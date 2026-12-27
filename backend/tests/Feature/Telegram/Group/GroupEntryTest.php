<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\Reservation;
use App\Models\User;
use App\Telegram\Conversation\DraftAction;
use App\Telegram\Group\GroupCard;
use App\Telegram\Group\GroupCards;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Screens\Button;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;

const PAYMENT = 'أحمد محمد 01112345678 دفع 5000';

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
});

it('takes a payment from one message to one saved payment (AC-62)', function () {
    saysInGroup($this->sameh, PAYMENT);
    expect(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد')->toContain('دفعة واردة')
        ->and(groupText())->toContain('أحمد محمد')->toContain('01112345678')->toContain('5,000 ج.م')->toContain('طريقة الدفع')
        ->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe(TelegramUpdate::max('update_id'))
        ->and(lastInGroup()->payload['protect_content'])->toBeTrue()
        ->and(FinancialTransaction::count())->toBe(0);

    tapsInGroup($this->sameh, 'نقدي');
    expect(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد')->and(FinancialTransaction::count())->toBe(0);
    $confirm = groupButtons()['تأكيد'];
    tapsInGroup($this->sameh, 'تأكيد');
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, $confirm);

    expect(FinancialTransaction::sole()->amount->piasters)->toBe(500_000)
        ->and(groupText())->toStartWith('✅')->toContain('5,000 ج.م')->toContain('سامح')->not->toContain('01112345678')
        ->and(sentToGroup())->toHaveCount(2); // the welcome message and the card
    announce();
    expect(sentToGroup())->toHaveCount(2);
});

it('takes a reservation with a share and a payment', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 حجز ربع عجل ودفع 5,000 جنيه إنستا باي');
    tapsInGroup($this->sister, 'تأكيد');

    expect(Reservation::sole()->share_units)->toBe(105)->and(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(500_000)
        ->and(groupText())->toStartWith('✅')->toContain(Reservation::sole()->reference)->toContain('سامح')->toContain('منى');
});

it('opens a second card for a new payment while the first one waits', function () {
    saysInGroup($this->sameh, PAYMENT);
    $first = lastInGroup();
    $answers = OperationDraft::sole()->answers;
    saysInGroup($this->sameh, 'سعيد علي 01212345678 دفع 700');

    expect(OperationDraft::count())->toBe(2)->and(groupText())->toContain('سعيد علي')->toContain('700')
        ->and(OperationDraft::query()->orderBy('id')->first()->answers)->toEqual($answers);
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, collect($first->payload['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('text', 'نقدي')['callback_data'], $first);
    expect(groupText())->toContain('أحمد محمد')->and(lastInGroup()->payload['message_id'])->toBe($first->fresh()->telegram_message_id);
});

it('opens another card for a reply that is clearly a new payment', function () {
    saysInGroup($this->sameh, PAYMENT);
    repliesInGroup($this->sister, 'سعيد علي 01212345678 دفع 700');

    expect(OperationDraft::count())->toBe(2)->and(groupText())->toContain('سعيد علي');
});

it('offers a private link for a farm payment and loses nothing', function () {
    saysInGroup($this->sameh, 'مزرعة الخير 50000');

    $draft = OperationDraft::sole();
    expect($draft)->type->toBeNull()->source_text->toBe('مزرعة الخير 50000')
        ->and(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد')
        ->and(array_keys(groupButtons()))->toBe(['دفعة واردة', 'حجز جديد', 'أكمل في الخاص', 'إلغاء'])
        ->and(groupButtons()['أكمل في الخاص'])->toBe("https://t.me/udhiyah_test_bot?start={$draft->reference}");
    tapsInGroup($this->sameh, 'دفعة واردة');
    expect($draft->fresh()->type)->toBe(DraftType::CustomerPayment)->and(groupText())->toContain('50,000 ج.م');
});

it('asks about a possible duplicate on the card, and any user can answer', function () {
    foreach ([1, 2] as $i) {
        saysInGroup($this->sameh, PAYMENT);
        tapsInGroup($this->sameh, 'نقدي');
        tapsInGroup($this->sameh, 'تأكيد');
    }
    expect(FinancialTransaction::count())->toBe(1)->and(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد');
    tapsInGroup($this->sister, 'نعم');
    expect(FinancialTransaction::count())->toBe(2)->and(groupText())->toStartWith('✅')->toContain('معاملة مشابهة');
});

it('adds a photo with a caption and as a reply without a question', function () {
    sendsPhotoInGroup($this->sameh, jpeg(), PAYMENT);
    expect(groupText())->toContain('أحمد محمد')->and(OperationDraft::sole()->attachments)->toHaveCount(1);
    $old = lastInGroup();
    sendsPhotoInGroup($this->sister, jpeg('another'), replyTo: $old);
    expect(OperationDraft::sole()->attachments)->toHaveCount(2)->and(sentToGroup())->toHaveCount(3);
    tapsInGroup($this->sameh, 'نقدي');
    tapsInGroup($this->sameh, 'تأكيد');
    expect(FinancialTransaction::sole()->receipts)->toHaveCount(2);
});

it('says how to add a receipt, and what is wrong with a file', function () {
    saysInGroup($this->sameh, PAYMENT);
    tapsInGroup($this->sameh, 'نقدي');
    expect(groupText())->toContain('كرد على هذه البطاقة');
    sendsPhotoInGroup($this->sameh, 'not a photo', replyTo: lastInGroup());
    expect(Attachment::count())->toBe(0)->and(groupText())->toContain('JPEG')->toContain('لم تُحفظ بعد');
    sendsPhotoInGroup($this->sameh, null, replyTo: lastInGroup());
    expect(OperationDraft::sole()->receipt_missing)->toBeTrue()->and(groupText())->toContain('أرسلها مرة أخرى')->and(groupButtons())->not->toHaveKey('تأكيد');
});

it('says once that editing the message changes nothing', function () {
    saysInGroup($this->sameh, PAYMENT);
    $edit = fn () => receive(['update_id' => nextUpdateId(), 'edited_message' => [...groupUpdate($this->sameh->telegramLink->telegram_user_id, 'أحمد محمد 01112345678 دفع 9000')['message'],
        'message_id' => GroupCard::sole()->source_message_id]]);
    $edit();
    expect(groupText())->toContain('تعديل الرسالة')->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe(GroupCard::sole()->source_message_id);
    $before = OutboxMessage::count();
    $edit();

    expect(OutboxMessage::count())->toBe($before)->and(TelegramUpdate::where('payload', 'like', '%9000%')->count())->toBe(0)
        ->and(OperationDraft::sole()->answers['amount'])->toBe(500_000);
});

it('tells the group when a message could not be handled, and keeps it', function () {
    app()->instance(GroupCards::class, new class extends GroupCards
    {
        public function __construct() {}

        public function open(TelegramUpdate $update, User $user, ?string $path): never
        {
            throw new RuntimeException('down');
        }
    });
    foreach ([1, 2, 3] as $attempt) {
        $attempt === 1 ? saysInGroup($this->sameh, PAYMENT) : app()->call([new ProcessTelegramChat($this->sameh->telegramLink->telegram_user_id), 'handle']);
    }

    expect(TelegramUpdate::query()->orderByDesc('id')->first()->status)->toBe(UpdateStatus::Failed)
        ->and(OperationDraft::sole()->source_text)->toBe(PAYMENT)
        ->and(groupText())->toContain('لم يُحفظ شيء')->not->toContain('أحمد')
        ->and(array_values(groupButtons()))->toBe(['https://t.me/udhiyah_test_bot?start='.OperationDraft::sole()->reference]);
});

it('never shows a button that opens a screen in the group', function () {
    $check = function (): void {
        foreach (groupButtons() as $label => $data) {
            expect($data)->toMatch('/^(1\|d\||https:\/\/t\.me\/udhiyah_test_bot\?start=)/', "{$label}: {$data}");
            if (str_starts_with($data, '1|d|')) {
                expect(explode('|', $data)[2])->not->toBeIn(['e', 'h', 'o']);
            }
        }
    };
    customer('01012345678', 'أحمد سعيد');
    customer('01512345678', 'أحمد سعيد');
    foreach (['مزرعة الخير 50000', 'أحمد سعيد دفع 5000', 'علي حسن 01212345678 حجز ربع', PAYMENT, PAYMENT] as $text) {
        saysInGroup($this->sameh, $text);
        $check();
        for ($i = 0; $i < 8 && ! str_starts_with(groupText(), '✅'); $i++) {
            $button = array_find(['تأكيد', 'نقدي', 'لا', 'دفعة واردة'], fn (string $label) => isset(groupButtons()[$label])) ?? array_key_first(array_filter(groupButtons(), fn ($d) => str_starts_with($d, '1|')));
            $button === null ? saysInGroup($this->sameh, '01098765432') : tapsInGroup($this->sameh, $button);
            $check();
        }
    }
    expect(FinancialTransaction::count())->toBeGreaterThan(0);
});

it('refuses presses that do not belong on a card of the group', function () {
    saysInGroup($this->sameh, PAYMENT);
    $draft = OperationDraft::sole();
    $before = lastInGroup()->id;
    $private = app(DraftService::class)->open(actor(), DraftType::Transfer);
    foreach ([Button::draft('x', DraftAction::Edit, $draft)->data, Button::draft('x', DraftAction::OtherKind, $draft)->data, Button::draft('x', DraftAction::Kind, $draft, 'transfer')->data,
        Button::draft('x', DraftAction::View, $private)->data, '1|s|m|0|0', '1|l|en', 'junk'] as $data) {
        pressesInGroup($this->sameh->telegramLink->telegram_user_id, $data);
        expect(groupNotice())->toBe('هذا الزر لم يعد يعمل.')->and(lastInGroup()->id)->toBe($before);
    }
});

it('answers a press of someone who is not a user and changes nothing', function () {
    saysInGroup($this->sameh, PAYMENT);
    [$before, $version] = [lastInGroup()->id, OperationDraft::sole()->version];
    pressesInGroup(555, groupButtons()['نقدي']);

    expect(OperationDraft::sole()->version)->toBe($version)->and(groupNotice())->not->toBeNull()->and(lastInGroup()->id)->toBe($before)
        ->and(TelegramUpdate::query()->orderByDesc('id')->first())->payload->toBeNull()->telegram_user_id->toBeNull();
});

it('leaves one line of a cancelled operation, with who cancelled it', function () {
    saysInGroup($this->sameh, PAYMENT);
    tapsInGroup($this->sister, 'إلغاء');

    expect(OperationDraft::sole()->state)->toBe(DraftState::Cancelled)->and(groupText())->toContain('منى')->toContain('لم يُحفظ شيء')->not->toContain('01112345678')
        ->and(substr_count(groupText(), "\n"))->toBe(0)->and(groupButtons())->toBe([])->and(Customer::count())->toBe(0);
});

/** Changes a message that was sent to the group before. */
function editsInGroup(User $u, int $messageId, string $text): void
{
    receive(['update_id' => nextUpdateId(), 'edited_message' => [...groupUpdate($u->telegramLink->telegram_user_id, $text)['message'], 'message_id' => $messageId]]);
}

it('says that a changed message is not read, whatever it was before', function () {
    saysInGroup($this->sameh, 'أحمد محمد');
    $talk = TelegramUpdate::max('update_id');
    editsInGroup($this->sameh, $talk, 'أحمد محمد يا جماعة');
    expect(groupTexts())->toBe([]);
    editsInGroup($this->sameh, $talk, PAYMENT);
    editsInGroup($this->sameh, $talk, PAYMENT);
    expect(groupTexts())->toHaveCount(1)->and(groupText())->toContain('رسالة جديدة')->and(OperationDraft::count())->toBe(0)
        ->and(TelegramUpdate::where('payload', 'like', '%01112345678%')->count())->toBe(0);
});

it('says how to correct what is saved, when its message is changed or the reply says it is wrong', function () {
    saysInGroup($this->sameh, PAYMENT.' كاش');
    $source = GroupCard::sole()->source_message_id;
    tapsInGroup($this->sameh, 'تأكيد');
    $card = lastInGroup();
    editsInGroup($this->sameh, $source, 'أحمد محمد 01112345678 دفع 500 كاش');
    expect(groupText())->toContain('لا يغيّر ما حُفظ')->and(groupButtons())->toHaveKey('تصحيح')->and(FinancialTransaction::sole()->amount->piasters)->toBe(500_000);
    $before = OutboxMessage::count();
    repliesInGroup($this->sameh, 'الله ينور', $card);
    expect(OutboxMessage::count())->toBe($before);
    repliesInGroup($this->sameh, 'المبلغ غلط', $card);
    expect(OutboxMessage::count())->toBe($before + 1)->and(groupButtons())->toHaveKey('تصحيح')->and(TelegramUpdate::where('payload', 'like', '%المبلغ غلط%')->count())->toBe(0);
});

it('says that an answer cannot be changed by changing the message', function () {
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    saysInGroup($this->sameh, '01112345678');
    editsInGroup($this->sameh, TelegramUpdate::max('update_id'), '01112345679');
    expect(groupText())->toContain('رسالة جديدة');
});

it('does not ignore an operation that comes with a file it cannot use', function () {
    $file = fn (string $caption) => ['document' => ['file_id' => 'H1', 'mime_type' => 'image/heic', 'file_size' => 900], ...($caption === '' ? [] : ['caption' => $caption])];
    saysInGroup($this->sameh, '', $file('أحمد محمد 01112345678 دفع 5000 كاش'));
    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000)->and(groupText())->toContain('JPEG');
    repliesInGroup($this->sameh, '', lastInGroup(), $file(''));
    expect(groupText())->toContain('JPEG')->and(groupTexts())->toHaveCount(2);
    $before = OutboxMessage::count();
    saysInGroup($this->sameh, '', $file('صورة العيد'));
    expect(OutboxMessage::count())->toBe($before)->and(TelegramUpdate::where('payload', 'like', '%العيد%')->count())->toBe(0);
});

it('completes the open card with a photo and what is written under it', function () {
    saysInGroup($this->sameh, 'أحمد دفع');
    sendsPhotoInGroup($this->sameh, jpeg(), '01112345678 5000');
    expect(OperationDraft::sole())->answers->toHaveKey('amount', 500_000)->attachments->toHaveCount(1);
});
