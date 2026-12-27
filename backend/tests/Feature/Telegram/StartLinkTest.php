<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Users\TelegramLinkService;
use App\Models\User;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Transport\OutboxMessage;

beforeEach(function () {
    fakeTelegram();
    currentSeason();
    account();
});

/** What Telegram sends when somebody opens the link. */
function opensLink(User $u, ?string $url): void
{
    expect($url)->toStartWith('https://t.me/udhiyah_test_bot?start=');
    $payload = substr((string) $url, strlen('https://t.me/udhiyah_test_bot?start='));
    expect($payload)->toMatch('/^[A-Za-z0-9_-]{1,64}$/D');
    says($u, "/start {$payload}");
}

/** A saved payment of a new customer, entered in the bot. */
function savedPayment(User $u, string $text = 'أحمد محمد 01112345678 دفع 5000'): FinancialTransaction
{
    says($u, $text);
    taps($u, 'نقدي');
    taps($u, 'تأكيد');

    return FinancialTransaction::query()->orderByDesc('id')->firstOrFail();
}

it('opens a record whose reference is typed while the bot waits for a receipt file', function () {
    $u = linkedUser();
    $tx = savedPayment($u);
    says($u, $tx->reference);
    taps($u, 'إرفاق إيصال');

    says($u, $tx->reference);

    expect(lastMessage($u))->toContain($tx->reference)->toContain('أحمد محمد')->not->toContain('غير متاح')
        ->and($u->fresh()->telegramLink)->not->toBeNull();
    // The question is no longer asked: a photo sent now must not go there by itself.
    sendsPhoto($u, jpeg());
    expect(OperationDraft::where('type', DraftType::AttachReceipt)->sole()->attachments)->toHaveCount(0);
});

it('opens a record, a draft and the unfinished operations from a link', function () {
    $u = linkedUser();
    $tx = savedPayment($u);
    opensLink($u, StartLink::open($tx->reference));
    expect(lastMessage($u))->toContain($tx->reference)->toContain('أحمد محمد');

    says($u, 'منى علي 01212345678 دفع 700');
    $draft = OperationDraft::query()->orderByDesc('id')->firstOrFail();
    says($u, '/menu');
    opensLink($u, StartLink::open($draft->reference));
    expect(lastButtons($u))->toContain('نقدي');

    opensLink($u, StartLink::pending());
    expect(lastMessage($u))->toContain('العمليات المعلقة: 1');
});

it('starts an operation from a link and keeps the unfinished one', function () {
    $u = linkedUser();
    $tx = savedPayment($u);
    says($u, 'منى علي 01212345678 دفع 700');

    opensLink($u, StartLink::start(DraftType::Correction, $tx->reference));

    $correction = OperationDraft::query()->orderByDesc('id')->firstOrFail();
    expect($correction->type)->toBe(DraftType::Correction)->and($correction->given()->value('transaction'))->toBe($tx->id)
        ->and(OperationDraft::where('state', DraftState::Pending)->count())->toBe(2);

    opensLink($u, StartLink::start(DraftType::CustomerPayment));
    expect(OperationDraft::query()->orderByDesc('id')->firstOrFail()->type)->toBe(DraftType::CustomerPayment);
});

it('shows the menu for a link it does not know', function (string $payload) {
    $u = linkedUser();
    says($u, "/start {$payload}");

    expect(lastButtons($u))->toContain('التقارير')->and(OperationDraft::count())->toBe(0);
})->with(['n-farm_price', 'n-correction', 'n-customer_payment-TX-0001', 'n-correction-TX-9999', 'n-correction-RES-0001', 'TX-9999', 'nothing', str_repeat('a', 65)]);

it('does not count a link as a wrong code of a stranger', function () {
    for ($i = 0; $i < 6; $i++) {
        strangerSays(555, '/start TX-0001');
    }
    expect(OutboxMessage::sole()->payload['text'])->toBe('هذا البوت خاص. اطلب رابط الربط من لوحة التحكم.');

    $u = user();
    strangerSays(555, '/start '.app(TelegramLinkService::class)->issueCode(actor(), $u));
    expect($u->fresh()->telegramLink?->telegram_user_id)->toBe(555);
});

it('leaves link buttons out while the bot has no username', function () {
    config(['telegram.username' => '']);

    expect(StartLink::open('TX-0001'))->toBeNull()->and(StartLink::pending())->toBeNull()
        ->and(StartLink::start(DraftType::Reservation))->toBeNull()->and(Button::link('x', null))->toBeNull();
});
