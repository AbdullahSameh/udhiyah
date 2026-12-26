<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Receipt;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    fakeTelegram();
    Storage::fake('receipts');
});

it('saves a photo with its caption as payment and receipt', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, jpeg(), 'أحمد محمد 01112345678 دفع 5,000 انستا باي');
    expect(lastMessage($u))->toContain('الإيصالات: 1', '5,000');
    taps($u, 'تأكيد');
    expect(FinancialTransaction::count())->toBe(1)->and(Receipt::sole()->transaction_id)->toBe(FinancialTransaction::sole()->id);
});

it('adds a photo sent while the card is open, and two photos sent together', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'أحمد محمد 01112345678 دفع 5,000 كاش');
    sendsPhoto($u, jpeg('1'));
    expect(lastMessage($u))->toContain('الإيصالات: 1');
    sendsPhoto($u, jpeg('2'), album: 'x');
    sendsPhoto($u, jpeg('3'), album: 'x');
    taps($u, 'تأكيد');
    expect(Receipt::count())->toBe(3)->and(OperationDraft::count())->toBe(1);
});

it('puts an album with a caption on one new operation', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, jpeg('1'), 'أحمد محمد 01112345678 دفع 5,000 كاش', 'x');
    sendsPhoto($u, jpeg('2'), album: 'x');
    expect(OperationDraft::sole()->attachments()->count())->toBe(2);
});

it('asks what a photo without words is', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, jpeg());
    expect(OperationDraft::sole()->type)->toBeNull()->and(lastMessage($u))->toContain('ما نوع العملية');
    taps($u, 'مصروف');
    taps($u, 'الذبح');
    says($u, '500');
    taps($u, 'نقدي');
    says($u, 'جزار');
    taps($u, 'تأكيد');
    expect(Receipt::count())->toBe(1);
});

it('starts a new operation for a photo whose caption is clearly one, while another card is open (A-31)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'علي 01012345678 دفع 1,000 كاش');
    sendsPhoto($u, jpeg(), 'أحمد محمد 01112345678 دفع 5,000 كاش');
    [$first, $second] = OperationDraft::query()->orderBy('id')->get()->all();
    expect($first->attachments()->count())->toBe(0)->and($second->attachments()->count())->toBe(1);
});

it('says that the photo is missing and does not hide it (Review Focus 5)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, null, 'أحمد محمد 01112345678 دفع 5,000 كاش');
    expect(lastMessage($u))->toContain('لم أستطع تنزيل الصورة', 'الإيصال لم يصل', '5,000')->and(lastButtons($u))->toContain('بدون إيصال')->not->toContain('تأكيد');
    sendsPhoto($u, jpeg());
    expect(lastButtons($u))->toContain('تأكيد')->and(lastMessage($u))->toContain('الإيصالات: 1')->not->toContain('لم يصل');

    sendsPhoto($u, null, 'علي 01012345678 دفع 700 كاش');
    taps($u, 'بدون إيصال');
    taps($u, 'تأكيد');
    expect(FinancialTransaction::sole()->receipts()->count())->toBe(0);
});

it('asks about a used receipt and a duplicate payment apart (AC-61)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    foreach ([1, 2] as $time) {
        sendsPhoto($u, jpeg(), 'أحمد محمد 01112345678 دفع 5,000 كاش');
        taps($u, 'تأكيد');
    }
    expect(FinancialTransaction::count())->toBe(1);
    taps($u, 'نعم، عملية مختلفة');
    expect(FinancialTransaction::count())->toBe(1);
    taps($u, 'نعم، نفس الإيصال');
    expect(FinancialTransaction::count())->toBe(2)->and(Receipt::count())->toBe(2);
});

it('refuses a page renamed to receipt.pdf and a voice note, and stores nothing', function () {
    $u = linkedUser();
    account();
    currentSeason();
    cache()->put('telegram-file:page', base64_encode('<html>hello</html>'));
    says($u, '', ['document' => ['file_id' => 'page', 'file_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'file_size' => 20]]);
    expect(lastMessage($u))->toContain('PDF');
    foreach ([['voice' => ['file_id' => 'v', 'duration' => 3]], ['video' => ['file_id' => 'v']], ['sticker' => ['file_id' => 's']], ['location' => ['latitude' => 1.0, 'longitude' => 2.0]],
        ['document' => ['file_id' => 'z', 'file_name' => 'a.zip', 'mime_type' => 'application/zip']]] as $message) {
        says($u, '', $message);
        expect(lastMessage($u))->toContain('أرسل نصًا أو صورة أو ملف PDF');
    }
    expect(Attachment::count())->toBe(0)->and(OperationDraft::count())->toBe(0);
});

it('accepts a PDF, and never downloads a file of a stranger', function () {
    $u = linkedUser();
    account();
    currentSeason();
    cache()->put('telegram-file:pdf', base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"));
    says($u, '', ['document' => ['file_id' => 'pdf', 'file_name' => 'r.pdf', 'mime_type' => 'application/pdf', 'file_size' => 60]]);
    expect(Attachment::count())->toBe(1);
    receive(messageUpdate(nextUpdateId(), '', 999, ['photo' => [['file_id' => 'stranger', 'width' => 1, 'height' => 1]]]));
    Http::assertNotSent(fn (Request $r) => ($r['file_id'] ?? null) === 'stranger');
    expect(TelegramUpdate::query()->orderByDesc('id')->first()->payload)->toBeNull();
});

it('tells before saving that a photo of a reservation without a payment is not kept', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, jpeg(), 'علي 01012345678 حجز ربع');
    expect(OperationDraft::sole()->type)->toBe(DraftType::Reservation)->and(lastMessage($u))->toContain('لن تُحفظ');
});

it('takes a receipt whose caption is no answer', function () {
    $u = linkedUser();
    $tx = pay(customer(), currentSeason(), '1,000');
    says($u, $tx->reference);
    taps($u, 'إرفاق إيصال');
    sendsPhoto($u, jpeg(), 'ايصال احمد');
    expect(lastMessage($u))->toContain('الإيصالات: 1')->not->toContain('غير متاح')->and(lastButtons($u))->toContain('تأكيد');
});

it('says that the photo was kept when only its caption is not understood', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'أحمد محمد 01112345678 دفع 5,000');
    sendsPhoto($u, jpeg(), 'تفضل');
    expect(lastMessage($u))->toContain('أُضيفت الصورة', 'طريقة الدفع')->and(OperationDraft::sole()->attachments()->count())->toBe(1);
    sendsPhoto($u, jpeg('2'), 'كاش');
    expect(lastMessage($u))->toContain('الإيصالات: 2')->and(lastButtons($u))->toContain('تأكيد');
});

it('says that a file is too big instead of asking for it again', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '', ['document' => ['file_id' => 'big', 'file_name' => 'r.pdf', 'mime_type' => 'application/pdf', 'file_size' => 11 * 1024 * 1024]]);
    expect(lastMessage($u))->toContain('10 ميجابايت')->not->toContain('أرسلها مرة أخرى')->and(OperationDraft::count())->toBe(0);
    Http::assertNotSent(fn (Request $r) => ($r['file_id'] ?? null) === 'big');
});
