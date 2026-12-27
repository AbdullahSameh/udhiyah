<?php

declare(strict_types=1);

use App\Domain\Audit\AuditService;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReceiptService;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Models\User;
use App\Support\WeightKg;
use App\Telegram\Group\AnnouncedOperation;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    fakeTelegram();
    Storage::fake('receipts');
    $this->travelTo('2026-12-27 12:04:00'); // 14:04 in Cairo
    $this->s = currentSeason();
    account();
    $this->u = linkedUser();
    $this->u->update(['name' => 'منى']);
});

/** Links the group and then does something, so that only the something is posted. */
function linkedThen(User $u, Closure $save): mixed
{
    test()->travel(1)->minutes(); // what was there before is older than the link
    teamGroup($u);
    test()->travel(1)->minutes();
    $result = separately($save);
    announce();

    return $result;
}

it('posts a payment from the panel once, with who, where and what remains', function () {
    $r = reservation($this->s, customer());
    $tx = linkedThen($this->u, fn () => payAs($this->u, $r, '5,000'));
    announce();

    expect(groupTexts())->toHaveCount(1)
        ->and(groupTexts()[0])->toStartWith('✅')->toContain($tx->reference)->toContain('5,000 ج.م')->toContain('أحمد محمد')->toContain($r->reference)->toContain('نقدي')->toContain('الخزنة')
        ->toContain('غير محدد')->toContain('منى')->toContain('من لوحة التحكم')->toContain('2026-12-27 14:06')->not->toContain('01112345678')
        ->and(lastInGroup()->payload)->not->toHaveKey('disable_notification')
        ->and(array_keys(groupButtons()))->toBe(['فتح العملية', 'فتح العميل', 'تصحيح', 'إضافة إيصال'])
        ->and(groupButtons()['تصحيح'])->toEndWith("?start=n-correction-{$tx->reference}")
        ->and(groupButtons()['فتح العميل'])->toEndWith("?start={$r->customer->reference}");
});

it('posts one notice for a reservation with a payment and a new customer', function () {
    linkedThen($this->u, fn () => post(draft(DraftType::Reservation, ['customer' => ['name' => 'علي', 'phones' => ['01212345678']], 'share' => '1/4', 'with_payment' => true, ...paid(50_000)]), ActorContext::telegram($this->u)));

    expect(groupTexts())->toHaveCount(1)
        ->and(groupTexts()[0])->toContain(FinancialTransaction::sole()->reference)->toContain('500 ج.م')->toContain(Reservation::sole()->reference)->toContain('1/4')->toContain('عميل جديد')->toContain('علي')->toContain('من البوت')->not->toContain('0121');
});

it('answers the first notice with a correction, old and new values and the reason (AC-64)', function () {
    $r = reservation($this->s, customer());
    $tx = linkedThen($this->u, fn () => payAs($this->u, $r, '20,000'));
    $first = lastInGroup();

    $this->travel(5)->minutes();
    $fixed = separately(fn () => app(CorrectionService::class)->correct(ActorContext::panel($this->u), $tx,
        new CustomerPaymentData($this->s, $r->customer, new Movement(egp('2,000'), account(), PaymentMethod::InstaPay, BusinessDate::today()), lines([[$r, '2,000']])), 'رقم زيادة', 'fix'));
    announce();

    expect(groupTexts())->toHaveCount(2)
        ->and(lastInGroup()->payload['text'])->toContain($tx->reference)->toContain($fixed->reference)->toContain('من 20,000 ج.م إلى 2,000 ج.م')->toContain('من نقدي إلى إنستا باي')->toContain('رقم زيادة')->toContain('منى')
        ->not->toContain('الخزنة') // it did not change
        ->and($first->fresh()->telegram_message_id)->not->toBeNull()
        ->and(lastInGroup()->payload['reply_parameters']['message_id'])->toBe($first->fresh()->telegram_message_id)
        ->and(groupButtons()['تصحيح'])->toEndWith("n-correction-{$fixed->reference}");

    separately(fn () => app(CorrectionService::class)->reverse(ActorContext::panel($this->u), $fixed, 'لم تحدث', 'undo'));
    announce();
    expect(lastInGroup()->payload['text'])->toContain($fixed->reference)->toContain('لم تحدث')->toContain('2,000 ج.م')->and(groupButtons())->not->toHaveKey('تصحيح');
});

it('warns about a possible duplicate, a used receipt and an earlier date', function () {
    $r = reservation($this->s, customer());
    $first = linkedThen($this->u, fn () => payAs($this->u, $r, '700', '2026-12-26'));
    expect(groupTexts()[0])->toContain('⚠️')->toContain('بتاريخ سابق: 2026-12-26')->not->toContain('معاملة مشابهة');

    separately(function () use ($r, $first) {
        app(ReceiptService::class)->attach(actor(), $first, temporaryFile(jpeg()));
        $again = payAs($this->u, $r, '700', '2026-12-26');
        app(ReceiptService::class)->attach(actor(), $again, temporaryFile(jpeg()), true);
    });
    announce();
    expect(lastInGroup()->payload['text'])->toContain('معاملة مشابهة: '.$first->reference)->toContain('نفس الإيصال مرفق مع: '.$first->reference)->and(groupButtons())->not->toHaveKey('إضافة إيصال');
});

it('is silent for a weight and rings for a price', function () {
    $c = cow(farmOrder($this->s));
    linkedThen($this->u, fn () => app(FarmService::class)->recordWeight(ActorContext::panel($this->u), $c, WeightKg::parse('450.5'), null, $c->fresh()->version));
    expect(lastInGroup()->payload)->disable_notification->toBeTrue()->text->toContain('450.50')->toContain($c->reference)
        ->and(array_keys(groupButtons()))->toBe(['فتح العملية']);

    separately(fn () => app(SeasonService::class)->setSellingPrice(ActorContext::panel($this->u), $this->s->fresh(), egp('210'), null, $this->s->fresh()->version));
    announce();
    expect(lastInGroup()->payload)->not->toHaveKey('disable_notification')->text->toContain('210 ج.م')->toContain('سعر البيع للكيلو');
});

it('posts every kind of operation without a phone number, notes or who it is for', function (string $type) {
    [$draft] = readyDraft(DraftType::from($type), $this->s);
    linkedThen($this->u, fn () => post($draft, ActorContext::telegram($this->u)));

    expect(groupTexts())->toHaveCount(1)
        ->and(groupTexts()[0])->toContain('منى')->toContain('من البوت')->toMatch('/^\S+ \p{Arabic}/u')
        ->not->toMatch('/01[0125]\d{8}|\+20/')->not->toMatch('/جار|يفضل الاتصال|الأولى|عجول|والد|الفيوم/u')
        ->not->toContain('تعذر');
})->with(array_keys(operationCases()));

it('posts what was saved while Telegram was down, once and in order (AC-65)', function () {
    $c = customer();
    $this->travel(1)->minutes();
    teamGroup($this->u);
    $isDown = true;
    Http::swap(new Factory);
    $id = 5000;
    Http::fake(function () use (&$isDown, &$id) {
        return $isDown ? Http::response('', 502) : Http::response(['ok' => true, 'result' => ['message_id' => ++$id]]);
    });
    $this->travel(1)->minutes();
    foreach (['100', '200'] as $egp) {
        separately(fn () => pay($c, $this->s, $egp));
        announce();
    }
    expect(OutboxMessage::where('status', OutboxStatus::Pending)->count())->toBe(2)->and(FinancialTransaction::count())->toBe(2);

    $isDown = false;
    $this->travel(5)->minutes();
    app()->call([new SendTelegramOutbox, 'handle']);
    announce();
    expect(groupTexts())->toHaveCount(2)->and(sentToGroup()->skip(1)->pluck('telegram_message_id')->all())->toBe([5001, 5002])
        ->and(groupTexts()[0])->toContain('100 ج.م')->and(groupTexts()[1])->toContain('200 ج.م');
});

it('goes on after an operation whose text cannot be made', function () {
    $c = customer();
    $this->travel(1)->minutes();
    teamGroup($this->u);
    $this->travel(1)->minutes();
    $audit = app(AuditService::class);
    separately(fn () => $audit->record(ActorContext::panel($this->u), 'allocation.created', 'financial_transaction', null, after: [])); // without an amount
    separately(fn () => $audit->record(ActorContext::panel($this->u), 'something.new', 'cow', null));
    separately(fn () => payAs($this->u, $c, '200'));
    announce();

    expect(groupTexts())->toHaveCount(3)
        ->and(groupTexts()[0])->toContain('تخصيص مبلغ')->toContain('منى')->toContain('2026-12-27 14:06')->toContain('لوحة التحكم')
        ->and(groupTexts()[1])->toContain('تم حفظ شيء')->toContain('منى')
        ->and(groupTexts()[2])->toContain('200 ج.م');
});

it('posts nothing from before the link, and nothing for a cancelled draft', function () {
    separately(fn () => pay(customer(), $this->s, '100'));
    linkedThen($this->u, fn () => app(DraftService::class)->cancel(actor(), draft(DraftType::CustomerPayment), 1));

    expect(groupTexts())->toBe([]);
    announce();
    expect(AnnouncedOperation::count())->toBe(2); // linking the group and the cancelled draft, each only marked
});

it('posts at most three in one run', function () {
    $c = customer();
    $this->travel(1)->minutes();
    teamGroup($this->u);
    $this->travel(1)->minutes();
    foreach (range(1, 4) as $i) {
        separately(fn () => pay($c, $this->s, "{$i}00"));
    }
    announce();
    expect(groupTexts())->toHaveCount(3);
    announce();
    expect(groupTexts())->toHaveCount(4)->and(groupTexts()[3])->toContain('400 ج.م');
});

it('saves a payment as before while the group is unlinked, paused or unreachable, and posts it later', function (TeamGroupStatus $status) {
    $groups = app(TeamGroupService::class);
    $this->travel(1)->minutes();
    teamGroup($this->u);
    $groups->setStatus($status);
    $this->travel(1)->minutes();
    separately(fn () => pay(customer(), $this->s, '100'));
    announce();
    expect(FinancialTransaction::count())->toBe(1)->and(groupTexts())->toBe([])->and(AnnouncedOperation::count())->toBe(0);

    $groups->setStatus(TeamGroupStatus::Active);
    announce();
    expect(groupTexts())->toHaveCount(1);
})->with([TeamGroupStatus::Paused, TeamGroupStatus::Unreachable]);
