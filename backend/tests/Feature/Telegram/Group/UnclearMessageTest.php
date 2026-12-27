<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\Reservation;
use App\Telegram\Group\GroupCard;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    fakeTelegram();
    currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sister = linkedUser();
    $this->travel(1)->minutes();
    teamGroup($this->sameh, $this->sister);
    $this->travel(1)->minutes();
});

it('names everything that is missing and takes it from one message (AC-69)', function () {
    saysInGroup($this->sameh, 'أحمد دفع');
    expect(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد')->and(groupText())->toContain('يبدو أنك تريد تسجيل دفعة')->toContain('أحمد')->toContain('من فضلك اكتب: رقم الهاتف، والمبلغ.')
        ->and(array_keys(groupButtons()))->toBe(['تعديل', 'إلغاء', 'ليست عملية']);
    saysInGroup($this->sameh, '01112345678 5000');
    expect(OperationDraft::count())->toBe(1)->and(groupText())->not->toContain('من فضلك اكتب')->toContain('5,000 ج.م')->and(groupButtons())->toHaveKey('نقدي')->not->toHaveKey('ليست عملية');
    tapsInGroup($this->sameh, 'نقدي');
    tapsInGroup($this->sameh, 'تأكيد');

    expect(FinancialTransaction::sole())->amount->piasters->toBe(500_000)->and(FinancialTransaction::sole()->customer->name)->toBe('أحمد');
});

it('asks only for what is still missing', function () {
    saysInGroup($this->sameh, 'حجز لأحمد');
    expect(groupText())->toContain('تسجيل حجز')->toContain('من فضلك اكتب: رقم الهاتف، والحصة، مثل 1/4.');
    saysInGroup($this->sameh, 'ربع');
    expect(groupText())->toContain('من فضلك اكتب: رقم الهاتف.')->toContain('1/4');
    repliesInGroup($this->sister, '01112345678 ودفع 5000 كاش');
    tapsInGroup($this->sister, 'تأكيد');

    expect(OperationDraft::count())->toBe(1)->and(Reservation::sole()->share_units)->toBe(105)->and(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(500_000);
});

it('takes the amount before the number', function () {
    saysInGroup($this->sameh, 'أحمد دفع');
    saysInGroup($this->sameh, '5000');
    expect(groupText())->toContain('من فضلك اكتب: رقم الهاتف.')->and(OperationDraft::sole()->answers['amount'])->toBe(500_000);
});

it('asks for an amount in words again, in digits', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع خمسة آلاف');
    expect(groupText())->toContain('المبلغ بالأرقام، مثل 5000');
    saysInGroup($this->sameh, '5000');
    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000);
});

it('asks for the kind, and takes it from the buttons or the next message', function (bool $isTyped) {
    saysInGroup($this->sameh, 'أحمد 5000');
    expect(groupText())->toContain('لم أفهم نوعها')->and(array_keys(groupButtons()))->toBe(['دفعة واردة', 'حجز جديد', 'أكمل في الخاص', 'إلغاء', 'ليست عملية']);
    $isTyped ? saysInGroup($this->sameh, 'دفع 01112345678') : tapsInGroup($this->sameh, 'دفعة واردة');
    $draft = OperationDraft::sole();
    expect($draft->type)->toBe(DraftType::CustomerPayment)->and($draft->answers['amount'])->toBe(500_000)->and($draft->given()->has('payer'))->toBe($isTyped);
})->with([true, false]);

it('opens a second card for another customer instead of completing the first', function (string $text) {
    saysInGroup($this->sameh, 'أحمد دفع 5000');
    saysInGroup($this->sameh, $text);

    expect(OperationDraft::count())->toBe(2)->and(OperationDraft::query()->orderBy('id')->first()->given()->has('payer'))->toBeFalse();
})->with(['another name' => 'سعيد 01212345678', 'another amount' => '01212345678 700', 'another kind' => '01212345678 حجز ربع']);

it('deletes everything about a message that was no operation', function () {
    Storage::fake('receipts');
    sendsPhotoInGroup($this->sameh, jpeg(), 'قسط العربية زكريا');
    $draft = OperationDraft::sole();
    expect(Attachment::count())->toBe(1)->and(Storage::disk('receipts')->allFiles())->toHaveCount(1);
    tapsInGroup($this->sister, 'ليست عملية');

    expect(OperationDraft::count())->toBe(0)->and(GroupCard::count())->toBe(0)->and(Attachment::count())->toBe(0)->and(Storage::disk('receipts')->allFiles())->toBe([])
        ->and(groupText())->toBe('تمام، لم يُسجل شيء.')->and(groupButtons())->toBe([])
        ->and(AuditLog::where('action', 'draft.discarded')->sole())->entity_id->toBe($draft->id)->after->toBeNull()->before->toBeNull();
    foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'") as $table) {
        expect(DB::scalar("SELECT count(*) FROM {$table->table_name} t WHERE t::text LIKE '%زكريا%'"))->toBe(0, $table->table_name);
    }
});

it('does not offer that once somebody answered', function () {
    saysInGroup($this->sameh, 'أحمد دفع');
    $discard = groupButtons()['ليست عملية'];
    saysInGroup($this->sameh, '5000');
    expect(groupButtons())->not->toHaveKey('ليست عملية');
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, $discard);
    expect(OperationDraft::count())->toBe(1);
});

it('says once that a word is no confirmation', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000 كاش');
    $card = lastInGroup();
    saysInGroup($this->sameh, 'تمام');
    expect(FinancialTransaction::count())->toBe(0)->and(groupText())->toBe('لم تُحفظ بعد. اضغط [تأكيد] على البطاقة.')
        ->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe(TelegramUpdate::max('update_id'));
    $before = OutboxMessage::count();
    saysInGroup($this->sameh, 'تمام');
    expect(OutboxMessage::count())->toBe($before);
    repliesInGroup($this->sister, 'تمام', $card);
    expect(OutboxMessage::count())->toBe($before + 1)->and(FinancialTransaction::count())->toBe(0);
});

it('says once how to answer a question for a name, and again for the next question', function () {
    saysInGroup($this->sameh, '01112345678 دفع');
    saysInGroup($this->sameh, 'أحمد');
    expect(groupText())->toBe('لو هذا رد على السؤال، اكتبه كرد على البطاقة.');
    $before = sentToGroup()->count();
    saysInGroup($this->sameh, 'أحمد');
    expect(sentToGroup()->count())->toBe($before);
    repliesInGroup($this->sameh, 'أحمد', OutboxMessage::find(GroupCard::sole()->outbox_id));
    expect(OperationDraft::sole()->given()->has('payer'))->toBeTrue();
    saysInGroup($this->sameh, 'تمام');
    expect(groupText())->toStartWith('لو هذا رد');
});

it('says nothing about talk long after the last answer, or of someone else', function () {
    saysInGroup($this->sameh, 'أحمد دفع 5000');
    $before = OutboxMessage::count();
    saysInGroup($this->sister, 'تمام');
    $this->travel(11)->minutes();
    saysInGroup($this->sameh, 'صباح الخير');
    expect(OutboxMessage::count())->toBe($before);
});

it('never leaves something that could be a payment without an answer', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000');
    $this->travel(30)->minutes();
    foreach (['سعيد 700', 'سعيد 700'] as $text) {
        saysInGroup($this->sameh, $text);
        expect(OperationDraft::count())->toBe(1)->and(groupText())->toContain('رد على البطاقة');
    }
    $this->travel(61)->minutes();
    saysInGroup($this->sameh, 'سعيد 700');
    expect(OperationDraft::count())->toBe(2);
});
