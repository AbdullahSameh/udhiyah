<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Finance\PaymentMethod;
use App\Support\Money;

it('reads a message without guessing', function (string $text, array $phones, array $egp, ?string $name) {
    $f = (new MessageReader)->read($text);
    expect($f->phones)->toBe($phones)->and(array_map(fn (Money $m) => $m->format(), $f->amounts))->toBe($egp)->and($f->name)->toBe($name);
})->with([
    ['أحمد محمد 01112345678 دفع 5,000', ['01112345678'], ['5,000'], 'أحمد محمد'],
    ['أحمد محمد +20 111 234 5678 دفع 3,000', ['+20 111 234 5678'], ['3,000'], 'أحمد محمد'],
    ['5000 01112345678', ['01112345678'], ['5,000'], null],
    ['٠١١١٢٣٤٥٦٧٨ محمود حول ٥٠٠٠ جنيه انستا باي', ['01112345678'], ['5,000'], 'محمود'],
    ['أحمد محمد 01112345678 حجز ربع عجل ودفع 5,000 جنيه إنستا باي', ['01112345678'], ['5,000'], 'أحمد محمد'],
    ['محمود 01012345678 دفع 50 ألف', ['01012345678'], ['50,000'], 'محمود'],
    ['محمود 01012345678 دفع 50ألف', ['01012345678'], ['50,000'], 'محمود'],
    ['محمود دفع 2.5 ألف', [], ['2,500'], 'محمود'],
    ['محمود 01012345678 دفع ٥ آلاف و500', ['01012345678'], ['5,000', '500'], 'محمود'],
    ['محمود 011123456789 دفع 5000', ['011123456789'], ['5,000'], 'محمود'],
    ['محمود دفع خمسة آلاف', [], [], 'محمود'],
    ['محمود دفع 50k', [], [], 'محمود'],
    ['محمود دفع 2 مليون', [], [], 'محمود'],
    ['محمود وزن 450 كيلو دفع 5000 يوم 1/5/2027', [], ['5,000'], 'محمود'],
    ['وردة 01012345678 دفعت 5000', ['01012345678'], ['5,000'], 'وردة'],
    ["علي حسن\n01012345678\nحول 5,000.", ['01012345678'], ['5,000'], 'علي حسن'],
    ['محمود 01012345678 01112345678 حجز', ['01012345678', '01112345678'], [], 'محمود'],
    ['1234 5678 9012 3456', [], [], null],
    ['ا 5000', [], ['5,000'], null],
    ['', [], [], null],
    // Review: part of a number is worse than no number.
    ['أحمد 01112345678 دفع 5 000', ['01112345678'], ['5,000'], 'أحمد'],
    ['دفع 50 000 جنيه', [], ['50,000'], null],
    ['دفع 1 000 000', [], ['1,000,000'], null],
    ['دفع 5 500', [], [], null],
    ['دفع 50 00', [], [], null],
    ['دفع ألف و500', [], [], null],
    ['دفع خمسة آلاف و500', [], [], null],
    ['دفع مليون و200 ألف', [], [], null],
    ['دفع 5 آلاف ونص', [], [], null],
    ['دفع 5 آلاف جنيه ونص', [], [], null],
    ['دفع 5 آلاف وخمسمية', [], [], null],
    ['دفع 5000 ربع عجل', [], ['5,000'], null],
    ['محمود 011123456 دفع', [], [], 'محمود'],
    ['سمية 01112345678 دفع 5000', ['01112345678'], ['5,000'], 'سمية'],
    ['محمد الجزار 01112345678 دفع 5000', ['01112345678'], ['5,000'], 'محمد الجزار'],
    ['أحمد ورد 01112345678 دفع 5000', ['01112345678'], ['5,000'], 'أحمد ورد'],
    ['ورد 01112345678 دفع 5000', ['01112345678'], ['5,000'], 'ورد'],
    ['دفع 5000 للجزار', [], ['5,000'], null],
]);

it('reads the share', function (string $text, ?string $share) {
    $read = (new MessageReader)->read($text)->share;
    expect($read === null ? null : (string) $read)->toBe($share);
})->with([
    ['حجز ربع', '1/4'], ['حجز نص عجل', '1/2'], ['حجز 2/7', '2/7'], ['حجز سبع', '1/7'], ['حجز تلت', '1/3'], ['يوم 12/11', null],
    ['دفع خمس آلاف', null], ['حجز ربع وسبع', null], ['دفع 5000', null],
    ['حجز 2 سبع', '2/7'], ['حجز 3 ارباع', '3/4'], ['حجز 2 ربع', '1/2'], ['حجز 5 ربع', null], ['حجز 2 وربع', null], ['حجز ثلاث ارباع', null], ['دفع 5 آلاف ونص', null], ['دفع 5000 ربع عجل', '1/4'],
]);

it('takes no money from the number of a share', function () {
    expect((new MessageReader)->read('أحمد 01112345678 حجز 2 سبع')->amounts)->toBe([]);
});

it('reads the method', function (string $text, ?PaymentMethod $method) {
    expect((new MessageReader)->read($text)->method)->toBe($method);
})->with([
    ['دفع 5000 كاش', PaymentMethod::Cash], ['فودافون كاش', PaymentMethod::VodafoneCash], ['إنستا', PaymentMethod::InstaPay], ['instapay', PaymentMethod::InstaPay],
    ['تحويل بنكي', PaymentMethod::BankTransfer], ['محفظة', PaymentMethod::OtherWallet], ['دفع 5000', null], ['كاش وانستا باي', null],
]);

it('opens a kind only when the message says it clearly (A-29)', function (string $text, bool $isOperation, ?DraftType $kind) {
    $f = (new MessageReader)->read($text);
    expect($f->isOperation())->toBe($isOperation)->and($f->kind())->toBe($kind);
})->with([
    ['أحمد 01112345678 دفع 5000', true, DraftType::CustomerPayment],
    ['أحمد 01112345678 حجز ربع', true, DraftType::Reservation],
    ['أحمد 01112345678 حجز ربع ودفع 5000', true, DraftType::Reservation],
    ['أحمد 01112345678 5000', true, null],
    ['حولت 50 ألف لمزرعة الخير', true, null],
    ['دفعة لمزرعة', true, null],
    ['رد 5000 لأحمد 01112345678', true, null],
    ['أحمد 01112345678 دفع 5000 للجزار', true, null],
    ['وردة 01112345678 دفع 5000', true, DraftType::CustomerPayment],
    ['أحمد محمد', false, null],
    ['01112345678', false, null],
    ['أحمد محمد 01112345678', false, null],
]);

it('tells a new operation from an answer (A-31, Review Focus 2)', function (string $text, bool $whileChoosing, bool $whileWriting) {
    $f = (new MessageReader)->read($text);
    expect($f->isClearlyNew(false))->toBe($whileChoosing)->and($f->isClearlyNew(true))->toBe($whileWriting);
})->with([
    ['دفع 5,000', false, false],
    ['5000', false, false],
    ['01112345678', false, false],
    ['أحمد محمد 01112345678', false, false],
    ['أحمد محمد 01112345678 دفع 5,000', true, true],
    ['أحمد 01112345678 حجز ربع', true, true],
    ['حولت 50 ألف لمزرعة الخير', true, false],
    ['رجع 500 لأنه اعتذر', true, false],
    ['أحمد 01112345678 5000', true, false],
]);
