<?php

declare(strict_types=1);

use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Telegram\Conversation\UpdateHandler;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;

beforeEach(fn () => fakeTelegram());

it('lets another user finish it from /pending (A-33)', function () {
    [$a, $b] = [linkedUser(), linkedUser()];
    account();
    currentSeason();
    says($a, 'أحمد محمد 01112345678 دفع 5,000 كاش');
    $d = OperationDraft::sole();
    says($b, '/pending');
    expect(implode(lastButtons($b)))->toContain($d->reference, 'دفعة واردة', 'أحمد محمد', '5,000', $a->name);
    taps($b, $d->reference);
    taps($b, 'تأكيد');
    expect($d->fresh())->created_by_user_id->toBe($a->id)->confirmed_by_user_id->toBe($b->id)
        ->and(FinancialTransaction::sole()->posted_by_user_id)->toBe($b->id);
    taps($a, 'تأكيد');
    expect(lastMessage($a))->toContain('تم الحفظ')->and(FinancialTransaction::count())->toBe(1);
    says($b, '/pending');
    expect(implode(lastButtons($b)))->not->toContain($d->reference);
});

it('puts a message that could not be handled in the inbox and says so (NFR-02)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    handleWith(fn () => throw new RuntimeException('أحمد 01112345678'));
    says($u, 'أحمد محمد 01112345678 دفع 5,000 كاش');
    foreach ([1, 2] as $again) {
        app()->call([new ProcessTelegramChat($u->telegramLink->telegram_user_id), 'handle']);
    }
    $d = OperationDraft::sole();
    expect(TelegramUpdate::sole()->status->value)->toBe('failed')
        ->and($d)->type->toBeNull()->source_text->toBe('أحمد محمد 01112345678 دفع 5,000 كاش')->created_by_user_id->toBe($u->id)
        ->and(lastMessage($u))->toBe('حدث خطأ ولم يُحفظ شيء. رسالتك في العمليات المعلقة.');
    app()->forgetInstance(UpdateHandler::class);
    says($u, $d->reference);
    taps($u, 'دفعة واردة');
    expect(lastMessage($u))->toContain('أحمد محمد', '5,000');
});

it('only says that a press failed', function () {
    $u = linkedUser();
    handleWith(fn () => throw new RuntimeException('no'));
    presses($u, '1|s|menu|0|0');
    foreach ([1, 2] as $again) {
        app()->call([new ProcessTelegramChat($u->telegramLink->telegram_user_id), 'handle']);
    }
    expect(OperationDraft::count())->toBe(0)->and(lastMessage($u))->toBe('حدث خطأ ولم يُحفظ شيء.');
});

it('answers nobody it does not know when an update fails', function () {
    handleWith(fn () => throw new RuntimeException('no'));
    strangerSays(999, 'دفع 5000');
    foreach ([1, 2] as $again) {
        app()->call([new ProcessTelegramChat(999), 'handle']);
    }
    expect(OperationDraft::count())->toBe(0)->and(OutboxMessage::count())->toBe(0);
});

it('shows a message without a kind by its text', function () {
    $u = linkedUser();
    currentSeason();
    farm();
    says($u, 'حولت 50 ألف لمزرعة الخير');
    says($u, '/pending');
    expect(implode(lastButtons($u)))->toContain('حولت 50 ألف')->and(OperationDraft::sole()->type)->toBe(null);
});
