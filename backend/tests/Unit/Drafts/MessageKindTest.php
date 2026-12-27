<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Intake\MessageKind;
use App\Domain\Drafts\Intake\MessageReader;

it('tells an operation, an unclear message and talk apart (A-40, A-55)', function (string $text, MessageKind $kind) {
    expect(new MessageReader()->read($text)->inGroup())->toBe($kind);
})->with([
    ['أحمد محمد 01112345678 دفع 5000', MessageKind::Recognized], ['أحمد دفع 5000', MessageKind::Recognized], ['01112345678 5000', MessageKind::Recognized],
    ['مزرعة الخير 50000', MessageKind::Recognized], ['01112345678 دفع 5000؟', MessageKind::Recognized],
    ['أحمد دفع', MessageKind::Unclear], ['دفع 5000', MessageKind::Unclear], ['حجز لأحمد', MessageKind::Unclear], ['أحمد محمد 01112345678', MessageKind::Unclear],
    ['أحمد 5000', MessageKind::Unclear], ['أحمد دفع خمسة آلاف', MessageKind::Unclear], ['أحمد خمسة آلاف', MessageKind::Unclear], ['أحمد ألف جنيه', MessageKind::Unclear], ['أحمد 5 500', MessageKind::Unclear],
    ['أحمد 0111234 دفع 5000', MessageKind::Unclear], ['أحمد 0111234', MessageKind::Unclear], ['أحمد ربع بقرة', MessageKind::Unclear], ['مزرعة 50000', MessageKind::Unclear], ['5000 كاش', MessageKind::Unclear],
    ['استلمت من أحمد محمد 01112345678 مبلغ 5000 كاش', MessageKind::Recognized], ['وصلني 5000 من أحمد', MessageKind::Recognized], ['أحمد سلمني 5000', MessageKind::Recognized],
    ['استلمت من أحمد', MessageKind::Unclear], ['بعت لأحمد 5000', MessageKind::Unclear], ['احجزلي ربع لأحمد', MessageKind::Unclear], ['أحمد حاجز ربع', MessageKind::Unclear], ['أحمد محجوزله ربع', MessageKind::Unclear],
    ['أحمد عايز ربع', MessageKind::Unclear], ['أحمد هياخد ربع', MessageKind::Unclear], ['أحمد ربع', MessageKind::Unclear],
    ['وصلت البيت', MessageKind::Talk], ['أخدت الدوا', MessageKind::Talk], ['أحمد وصل الساعة 5', MessageKind::Talk], ['أحمد رجع الساعة 5', MessageKind::Talk], ['بعت لك الصورة', MessageKind::Talk],
    ['أحمد عايز ربع ساعة', MessageKind::Talk], ['أحمد عايز ربع كيلو', MessageKind::Talk], ['سلملي على أحمد', MessageKind::Talk], ['سنة 2026 كانت صعبة', MessageKind::Talk],
    ['صباح الخير', MessageKind::Talk], ['تمام', MessageKind::Talk], ['رجعت البيت', MessageKind::Talk], ['هاجي الساعة 5', MessageKind::Talk], ['هاجي بعد نص ساعة', MessageKind::Talk],
    ['ألف مبروك', MessageKind::Talk], ['ألف سلامة يا أحمد', MessageKind::Talk], ['هو أحمد دفع؟', MessageKind::Talk], ['أحمد دفع 5000؟', MessageKind::Talk], ['Ahmed paid 5000?', MessageKind::Talk],
    ['العجل عند المزرعة', MessageKind::Talk], ['خمسة', MessageKind::Talk], ['5000', MessageKind::Talk], ['', MessageKind::Talk], ['👍', MessageKind::Talk], ['الوزن 450 كيلو', MessageKind::Talk],
]);

it('says which kind the words mean', function (string $text, ?DraftType $type) {
    expect(new MessageReader()->read($text)->kindInGroup())->toBe($type);
})->with([
    ['أحمد دفع', DraftType::CustomerPayment], ['حجز لأحمد', DraftType::Reservation], ['أحمد حجز ودفع 500', DraftType::Reservation], ['أحمد ربع بقرة', DraftType::Reservation],
    ['استلمت من أحمد 5000', DraftType::CustomerPayment], ['أحمد دفعلي 5000', DraftType::CustomerPayment], ['أخدت من أحمد 5000', DraftType::CustomerPayment], ['أحمد بعتلي 5000', DraftType::CustomerPayment],
    ['أحمد عايز ربع', DraftType::Reservation], ['احجزلي ربع لأحمد', DraftType::Reservation], ['أحمد ربع', DraftType::Reservation], ['الجزار استلم 3000', null], ['المزرعة استلمت 5000', null], ['بعت لأحمد 5000', null],
    ['أحمد 5000', null], ['دفعت للمزرعة 5000', null], ['01112345678', null],
]);

it('takes no verb for a name', function (string $text) {
    expect(new MessageReader()->read($text)->name)->toBe('أحمد');
})->with(['استلمت من أحمد 5000', 'أخدت من أحمد 5000', 'خدت من أحمد 5000', 'وصلني 5000 من أحمد', 'تم استلام 5000 من أحمد', 'أحمد سلمني 5000', 'أحمد دفعلي 5000', 'أحمد بعتلي 5000', 'أحمد حوللي 5000',
    'قبضت 5000 من أحمد', 'احجزلي ربع لأحمد', 'أحمد حاجز ربع', 'أحمد محجوزله ربع', 'أحمد عايز ربع', 'أحمد عاوز يحجز ربع', 'أحمد هياخد ربع', 'بعت لأحمد 5000']);

it('reads the name after a preposition', function (string $text, string $name) {
    expect(new MessageReader()->read($text)->name)->toBe($name);
})->with([['حجز لأحمد', 'أحمد'], ['حجز لإبراهيم علي', 'إبراهيم علي'], ['حجز ليلى', 'ليلى'], ['حجز لؤي', 'لؤي'], ['لأحمد محمد حجز ربع', 'أحمد محمد']]);

it('takes a payment from a woman for money that came in, and asks when somebody may have paid it out', function (string $text, ?DraftType $type) {
    $facts = new MessageReader()->read($text);
    expect($facts->kindInGroup())->toBe($type)->and($facts->kind())->toBe($type);
})->with([
    ['الحاجة عزة. 01230965352 دفعت 24000', DraftType::CustomerPayment], ['01230965352 الحاجه عزه دفعت 24000 كاش', DraftType::CustomerPayment], ['وردة 01012345678 حولت 5000 جنيه انستا باي', DraftType::CustomerPayment],
    ['أم أحمد دفعت 5000 01012345678', DraftType::CustomerPayment], ['مدام نجلاء 01012345678 دفعت 5000 عربون', DraftType::CustomerPayment],
    ['دفعت 5000 01012345678', null], ['دفعت لعزة 01012345678 5000', null], ['أنا دفعت 5000 01012345678', null], ['أحمد 01012345678 دفعت 5000', null], ['وردة 01012345678 دفعت لها 5000', null],
    ['وردة 01012345678 دفعت 5000 للمزرعة', null], ['وردة 01012345678 دفعت 5000 للعميل', null], ['وردة 01012345678 رجعت 5000', null], ['وردة 01012345678 دفعت ورجعت 5000', null], ['الحاجة عزة دفعت 5000', null],
]);

it('takes no way of paying for a name', function (string $text) {
    expect(new MessageReader()->read($text)->name)->toBe('أحمد');
})->with(['دفع 5000 انستا باي أحمد 01012345678', 'استلمت 5000 انستاباي، من أحمد', 'تحويل بنكي 5000 من أحمد', 'بفودافون كاش 5000 من أحمد', 'انستا 5000 من أحمد']);
