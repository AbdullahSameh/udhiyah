<?php

declare(strict_types=1);

use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Telegram\Jobs\ProcessTelegramChat;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    fakeTelegram();
    currentSeason();
    account();
    $this->sameh = linkedUser();
    $this->sister = linkedUser();
    $this->sameh->update(['name' => 'سامح']);
    $this->sister->update(['name' => 'منى']);
    $this->travel(1)->minutes();
    teamGroup($this->sameh, $this->sister);
    $this->travel(1)->minutes();
});

it('asks for the number when the message has only a name, and takes it with and without a reply', function (bool $isReply) {
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    expect(groupText())->toContain('رقم')->toContain('أحمد محمد')->and(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد');
    $card = lastInGroup();
    $isReply ? repliesInGroup($this->sameh, '٠١١١٢٣٤٥٦٧٨') : saysInGroup($this->sameh, '٠١١١٢٣٤٥٦٧٨');

    expect(OperationDraft::sole()->given()->has('payer'))->toBeTrue()->and(lastInGroup()->id)->toBeGreaterThan($card->id);
    $shrunk = OutboxMessage::query()->where('payload->message_id', $card->telegram_message_id)->sole();
    expect($shrunk->payload)->not->toHaveKey('reply_markup')->and($shrunk->payload['text'])->not->toContain("\n")->not->toContain('5,000')
        ->and(groupText())->toContain('طريقة الدفع')->toContain('01112345678');
})->with([true, false]);

it('never takes talk for an answer while a question is open', function (string $question, string $talk) {
    saysInGroup($this->sameh, $question);
    $version = OperationDraft::sole()->version;
    saysInGroup($this->sameh, $talk);

    expect(OperationDraft::sole()->version)->toBe($version)->and(FinancialTransaction::count())->toBe(0)
        ->and(TelegramUpdate::query()->orderByDesc('id')->first())->status->toBe(UpdateStatus::Ignored)
        ->and(TelegramUpdate::where('payload->message->text', $talk)->count())->toBe(0);
})->with(['أحمد محمد دفع', 'محمد 01112345678 دفع', 'أحمد محمد 01112345678 دفع 5000'])->with(['5000 كتير أوي', 'أحمد', 'تمام', 'مين ده؟', 'نعم', 'الساعة 5']);

it('takes a typed amount, share, method or date that is the whole message', function () {
    saysInGroup($this->sameh, 'محمد علي 01112345678 دفع');
    saysInGroup($this->sameh, '٥٠٠٠ جنيه');
    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000);
    saysInGroup($this->sameh, 'كاش');
    expect(OperationDraft::sole()->answers['method'])->toBe('cash');
    saysInGroup($this->sameh, 'سعيد 01212345678 حجز');
    saysInGroup($this->sameh, 'ربع بقرة');
    expect(OperationDraft::query()->orderByDesc('id')->first()->answers['share'])->toBe(105)->and(OperationDraft::count())->toBe(2);
});

it('takes an answer without a reply only from the person who touched the card last, and for an hour', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع');
    saysInGroup($this->sister, '5000');
    expect(OperationDraft::sole()->answers)->not->toHaveKey('amount');
    $this->travel(61)->minutes();
    saysInGroup($this->sameh, '5000');
    expect(OperationDraft::sole()->answers)->not->toHaveKey('amount');
    repliesInGroup($this->sister, '5000');
    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000);
    saysInGroup($this->sister, 'كاش');
    expect(OperationDraft::sole()->answers['method'])->toBe('cash');
});

it('says what is wrong with an answer in a reply, and keeps the question', function () {
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    $version = OperationDraft::sole()->version;
    repliesInGroup($this->sameh, '0111234');

    expect(OperationDraft::sole()->version)->toBe($version)->and(strtok(groupText(), "\n"))->toContain('لم تُحفظ بعد')->and(groupText())->toContain('0111234');
});

it('lets another user answer by a reply and press, and keeps who wrote and who confirmed', function () {
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    repliesInGroup($this->sister, '01112345678');
    tapsInGroup($this->sister, 'نقدي');
    tapsInGroup($this->sister, 'تأكيد');

    expect(OperationDraft::sole())->created_by_user_id->toBe($this->sameh->id)->confirmed_by_user_id->toBe($this->sister->id)
        ->and(groupText())->toContain('كتبها: سامح')->toContain('أكّدها: منى');
});

it('answers an older card of the same operation too', function () {
    saysInGroup($this->sameh, 'أحمد محمد دفع');
    $old = lastInGroup();
    repliesInGroup($this->sameh, '01112345678');
    repliesInGroup($this->sameh, '5000', $old);

    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000);
});

it('does nothing for a press on an old card', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع');
    [$old, $cancel] = [lastInGroup(), groupButtons()['إلغاء']];
    saysInGroup($this->sameh, '5000');
    $new = lastInGroup()->id;
    pressesInGroup($this->sameh->telegramLink->telegram_user_id, $cancel, $old);

    expect(OperationDraft::sole()->isOpen())->toBeTrue()->and(groupNotice())->toBe('هذا الزر لم يعد يعمل.')->and(lastInGroup()->id)->toBe($new);
});

it('keeps an answer that is sent before the worker has made the card', function () {
    Queue::fake();
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    saysInGroup($this->sameh, '01112345678');
    saysInGroup($this->sameh, 'تمام');
    expect(TelegramUpdate::where('status', UpdateStatus::Received)->count())->toBe(2);
    app()->call([new ProcessTelegramChat($this->sameh->telegramLink->telegram_user_id), 'handle']);

    expect(OperationDraft::sole()->given()->has('payer'))->toBeTrue();
});

it('keeps the private question of a user apart from the group', function () {
    says($this->sameh, 'سعيد علي 01212345678 دفع 700');
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    says($this->sameh, 'كاش');
    saysInGroup($this->sameh, '01112345678');
    [$private, $group] = OperationDraft::query()->orderBy('id')->get()->all();

    expect($private->answers['method'])->toBe('cash')->and($group->answers)->not->toHaveKey('method')->and($group->given()->has('payer'))->toBeTrue()
        ->and(lastMessage($this->sameh))->not->toContain('أحمد')->and(groupText())->not->toContain('سعيد');
});

it('stores only the number of the message that is replied to', function () {
    saysInGroup($this->sameh, 'أحمد محمد دفع 5000');
    repliesInGroup($this->sameh, '01112345678');

    expect(TelegramUpdate::query()->orderByDesc('id')->first()->payload['message']['reply_to_message'])->toHaveKeys(['message_id'])->toHaveCount(1)
        ->and(TelegramUpdate::where('payload', 'like', '%النص القديم%')->count())->toBe(0);
    tapsInGroup($this->sameh, 'نقدي');
    expect(TelegramUpdate::where('payload', 'like', '%نص البطاقة%')->count())->toBe(0);
});

it('takes no reply to another person for an answer', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع');
    saysInGroup($this->sister, 'التلاجة بكام؟');
    $toOther = ['reply_to_message' => ['message_id' => TelegramUpdate::max('update_id'), 'from' => ['id' => $this->sister->telegramLink->telegram_user_id, 'is_bot' => false], 'text' => 'التلاجة بكام؟']];
    saysInGroup($this->sameh, '9000', $toOther);
    expect(OperationDraft::sole()->answers)->not->toHaveKey('amount');
    saysInGroup($this->sameh, '5000');
    expect(OperationDraft::sole()->answers['amount'])->toBe(500_000);
});

it('names the button to press also after another button was pressed', function () {
    saysInGroup($this->sameh, 'أحمد محمد 01112345678 دفع 5000');
    tapsInGroup($this->sameh, 'نقدي');
    saysInGroup($this->sameh, 'تمام');
    expect(groupText())->toContain('تأكيد');
});
