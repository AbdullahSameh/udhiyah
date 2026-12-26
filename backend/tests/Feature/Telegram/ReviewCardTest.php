<?php

declare(strict_types=1);

use App\Domain\Customers\CustomerService;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\ReceiptService;
use App\Telegram\Conversation\ReviewCard;
use App\Telegram\Conversation\Wizard;

beforeEach(function () {
    fakeTelegram();
    app()->setLocale('ar');
});

function cardOf(OperationDraft $d): string
{
    return app(ReviewCard::class)->for($d)->text;
}

it('writes every operation in full, before and after saving', function (DraftType $type, string $locale) {
    app()->setLocale($locale);
    [$d] = readyDraft($type);
    $card = app(ReviewCard::class)->for($d);
    expect($card->text)->not->toContain('domain.', 'array', 'null')->and($card->rows)->not->toBe([]);
    foreach (app(DraftService::class)->fieldsOf($d) as $field) {
        expect(app(Wizard::class)->question($d, $field)->text)->not->toBe('');
    }
    if ($locale === 'en') {
        expect(preg_match('/\p{Arabic}{3,}(?=[:؟])/u', $card->text))->toBe(0);
    }
    $saved = app(ReviewCard::class)->saved(post($d), linkedUser());
    expect($saved->text)->toContain('✅');
})->with(DraftType::cases())->with(['ar', 'en']);

it('shows what the payment covers and what stays as credit (A-36)', function () {
    $s = season(priceEgp: '200', feeEgp: '5,000');
    $r = finalReservation($s);
    pay($r->customer, $s, '21,750', [[$r, '21,750']]);
    $d = draft(DraftType::CustomerPayment, ['payer' => $r->customer_id, ...paid(500_000)]);
    expect(cardOf($d))->toContain('2,000', '3,000', '21,750', $r->reference);
});

it('says how much of it was paid before, and that a photo is not kept without a payment', function () {
    $s = season();
    $d = draft(DraftType::Reservation, ['customer' => customer()->id, 'share' => '1/4', 'with_payment' => true, ...paid(100_000)]);
    $file = app(ReceiptService::class)->store(actor(), temporaryFile(jpeg()));
    $d = app(DraftService::class)->addReceipt(actor(), $d, $file);
    expect(cardOf($d))->toContain('الإيصالات: 1');
    $d = app(DraftService::class)->answer(actor(), $d, ['with_payment' => false], $d->version);
    expect(cardOf($d))->toContain('لن تُحفظ');
});

it('names 10 changed reservations and counts the others', function () {
    $s = season(priceEgp: '200', feeEgp: '5,000');
    foreach (range(1, 12) as $i) {
        finalReservation($s, sprintf('010123456%02d', $i), "عميل {$i}");
    }
    $text = cardOf(draft(DraftType::SellingPrice, ['price' => 21_000, 'reason' => 'اتفاق جديد']));
    expect(substr_count($text, 'RES-'))->toBe(10)->and($text)->toContain('2 غيرها');
});

it('shows what a correction changes', function () {
    $s = season();
    $tx = pay(customer(), $s, '5,000');
    $d = draft(DraftType::Correction, ['transaction' => $tx->id, 'amount' => 600_000, 'reason' => 'خطأ']);
    expect(cardOf($d))->toContain('من 5,000 ج.م إلى 6,000 ج.م', $tx->reference);
    post($d);
    expect(FinancialTransaction::count())->toBe(3);
});

it('shows a customer called <b>علي</b> & co exactly as typed', function () {
    $name = '<b>علي</b> & co';
    $c = app(CustomerService::class)->create(actor(), $name, ['01112345678']);
    season();
    expect(cardOf(draft(DraftType::CustomerPayment, ['payer' => $c->id, ...paid(1_000)])))->toContain($name);
});

it('says 0 is free, and never reads it as unknown (D-25)', function () {
    season();
    expect(cardOf(draft(DraftType::SlaughterFee, ['fee' => 0])))->toContain('0 (مجانًا)');
});
