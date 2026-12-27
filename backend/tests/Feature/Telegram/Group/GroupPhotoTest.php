<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\FinancialTransaction;
use App\Telegram\Group\HeldPhoto;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const PAID = 'أحمد محمد 01112345678 دفع 5000';
const ASKS = 'هل الصورة التي أرسلتها إيصال هذه العملية؟';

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

function neverDownloaded(): void
{
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'getFile'));
    expect(Attachment::count())->toBe(0);
}

it('asks about a photo sent before the payment and attaches it after yes (AC-68)', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    expect(sentToGroup())->toHaveCount(1);
    $this->travel(90)->seconds();
    saysInGroup($this->sameh, PAID);
    expect(groupText())->toContain(ASKS)->toContain('أحمد محمد')->and(array_keys(groupButtons()))->toBe(['نعم، أرفقها', 'لا', 'تعديل', 'إلغاء']);
    neverDownloaded();
    tapsInGroup($this->sameh, 'نعم');
    expect(OperationDraft::sole()->attachments)->toHaveCount(1)->and(groupText())->toContain('طريقة الدفع')->and(HeldPhoto::count())->toBe(0);
    tapsInGroup($this->sameh, 'نقدي');
    tapsInGroup($this->sameh, 'تأكيد');

    expect(FinancialTransaction::sole()->receipts)->toHaveCount(1);
});

it('attaches nothing after no, and never downloads it', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sameh, PAID);
    tapsInGroup($this->sister, 'لا');
    expect(groupText())->toContain('طريقة الدفع')->not->toContain(ASKS);
    tapsInGroup($this->sameh, 'نقدي');
    tapsInGroup($this->sameh, 'تأكيد');
    $this->travel(5)->minutes();
    announce();

    neverDownloaded();
    expect(FinancialTransaction::count())->toBe(1)->and(HeldPhoto::count())->toBe(0)->and(groupTexts())->toHaveCount(1); // the card, and nothing about the photo
});

it('forgets a photo after two minutes and says so once', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    $photo = TelegramUpdate::max('update_id');
    $this->travel(119)->seconds();
    announce();
    expect(groupTexts())->toBe([]);
    $this->travel(20)->seconds();
    announce();
    announce();
    expect(groupTexts())->toHaveCount(1)->and(groupText())->toContain('لم يُسجل شيء')->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe($photo)
        ->and(HeldPhoto::count())->toBe(0);
    neverDownloaded();
});

it('asks up to two minutes after the photo, by the time of Telegram', function (int $seconds, bool $isAsked) {
    sendsPhotoInGroup($this->sameh, jpeg());
    $this->travel($seconds)->seconds();
    saysInGroup($this->sameh, PAID);
    expect(str_contains(groupText(), ASKS))->toBe($isAsked);
})->with([[120, true], [121, false]]);

it('says one line about an album nobody needed', function () {
    foreach ([1, 2, 3] as $i) {
        sendsPhotoInGroup($this->sameh, jpeg((string) $i), album: 'a1');
    }
    $this->travel(3)->minutes();
    announce();
    expect(groupTexts())->toHaveCount(1);
});

it('takes no photo of another person', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sister, PAID);
    expect(groupText())->not->toContain(ASKS);
});

it('takes none of two photos', function (?string $album) {
    sendsPhotoInGroup($this->sameh, jpeg('1'), album: $album);
    sendsPhotoInGroup($this->sameh, jpeg('2'), album: $album);
    saysInGroup($this->sameh, PAID);
    expect(groupText())->toContain('أكثر من صورة')->not->toContain(ASKS)->and(HeldPhoto::count())->toBe(0);
    neverDownloaded();
})->with([null, 'a1']);

it('keeps a photo for the payment after a reservation without one', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sameh, 'سعيد علي 01212345678 حجز ربع');
    expect(groupText())->not->toContain(ASKS);
    saysInGroup($this->sameh, PAID);
    expect(groupText())->toContain(ASKS)->toContain('أحمد محمد');
});

it('asks about a photo sent while a card is open, and offers it to the next operation after no', function () {
    saysInGroup($this->sameh, PAID);
    sendsPhotoInGroup($this->sameh, jpeg());
    expect(groupText())->toContain(ASKS)->toContain('أحمد محمد');
    tapsInGroup($this->sameh, 'لا');
    saysInGroup($this->sameh, 'سعيد علي 01212345678 دفع 700');
    expect(groupText())->toContain(ASKS)->toContain('سعيد علي');
    tapsInGroup($this->sameh, 'نعم');
    [$first, $second] = OperationDraft::query()->orderBy('id')->get()->all();
    expect($first->attachments)->toHaveCount(0)->and($second->attachments)->toHaveCount(1);
});

it('says so when more photos follow while a card is open, also three of an album', function () {
    saysInGroup($this->sameh, PAID);
    foreach ([1, 2, 3] as $i) {
        sendsPhotoInGroup($this->sameh, jpeg((string) $i), album: 'a1');
    }
    expect(groupText())->toContain('أكثر من صورة')->not->toContain(ASKS)->and(HeldPhoto::count())->toBe(0);
    neverDownloaded();
});

it('takes a photo with talk under it for one without, and does not keep the talk', function () {
    sendsPhotoInGroup($this->sameh, jpeg(), 'الإيصال اهو يا جماعة');
    expect(TelegramUpdate::where('payload', 'like', '%الإيصال اهو%')->count())->toBe(0)->and(TelegramUpdate::query()->orderByDesc('id')->first())->status->toBe(UpdateStatus::Ignored)->payload->toBeNull();
    saysInGroup($this->sameh, PAID);
    expect(groupText())->toContain(ASKS);
});

it('takes the other photos of an album whose caption is a payment', function () {
    sendsPhotoInGroup($this->sameh, jpeg('1'), PAID, album: 'a1');
    sendsPhotoInGroup($this->sameh, jpeg('2'), album: 'a1');
    expect(OperationDraft::sole()->attachments)->toHaveCount(2)->and(HeldPhoto::count())->toBe(0);
});

it('waits with the question until the kind is known', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sameh, 'أحمد 5000');
    expect(groupText())->not->toContain(ASKS)->and(groupButtons())->toHaveKey('دفعة واردة');
    tapsInGroup($this->sameh, 'دفعة واردة');
    expect(groupText())->toContain(ASKS);
});

it('keeps a photo whose message waits for a stopped worker', function () {
    Queue::fake();
    sendsPhotoInGroup($this->sameh, jpeg());
    $this->travel(60)->seconds();
    saysInGroup($this->sameh, PAID);
    $this->travel(60)->minutes();
    announce();
    app()->call([new ProcessTelegramChat($this->sameh->telegramLink->telegram_user_id), 'handle']);
    expect(groupText())->toContain(ASKS);
});

it('offers no confirmation before the question about the photo is answered', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sameh, PAID.' كاش');
    $draft = OperationDraft::sole();
    expect(groupButtons())->not->toHaveKey('تأكيد');
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, "1|d|c|{$draft->id}|{$draft->version}|");
    expect(FinancialTransaction::count())->toBe(0);
    tapsInGroup($this->sameh, 'نعم');
    tapsInGroup($this->sameh, 'تأكيد');
    expect(FinancialTransaction::sole()->receipts)->toHaveCount(1);
});

it('asks for the photo again when Telegram does not deliver it, and names one that is too big', function () {
    sendsPhotoInGroup($this->sameh, null);
    saysInGroup($this->sameh, PAID.' كاش');
    tapsInGroup($this->sameh, 'نعم');
    expect(OperationDraft::sole()->receipt_missing)->toBeTrue()->and(groupText())->toContain('مرة أخرى');

    saysInGroup($this->sister, '', ['document' => ['file_id' => 'big', 'mime_type' => 'application/pdf', 'file_size' => 11 * 1024 * 1024]]);
    saysInGroup($this->sister, 'سعيد علي 01212345678 دفع 700');
    expect(groupText())->toContain('10 ميجابايت')->not->toContain(ASKS);
});

it('attaches a receipt used before only after its own question', function () {
    sendsPhotoInGroup($this->sameh, jpeg('same'), PAID.' كاش');
    tapsInGroup($this->sameh, 'تأكيد');
    sendsPhotoInGroup($this->sameh, jpeg('same'));
    saysInGroup($this->sameh, 'سعيد علي 01212345678 دفع 700 كاش');
    tapsInGroup($this->sameh, 'نعم');
    tapsInGroup($this->sameh, 'تأكيد');
    expect(FinancialTransaction::count())->toBe(1)->and(groupButtons())->toHaveKey('نعم، نفس الإيصال');
    tapsInGroup($this->sameh, 'نعم، نفس الإيصال');
    expect(FinancialTransaction::count())->toBe(2);
});

it('forgets the photo of an operation that was finished elsewhere', function () {
    sendsPhotoInGroup($this->sameh, jpeg());
    saysInGroup($this->sameh, PAID.' كاش');
    post(OperationDraft::sole());
    announce();
    expect(HeldPhoto::count())->toBe(0)->and(OperationDraft::sole()->type)->toBe(DraftType::CustomerPayment);
    neverDownloaded();
});
