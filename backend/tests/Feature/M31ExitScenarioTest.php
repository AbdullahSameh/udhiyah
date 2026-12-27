<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\FinanceCheck;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\TransactionType;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Presentation\NoticeLevel;
use App\Support\WeightKg;
use App\Telegram\Group\AnnouncedOperation;
use App\Telegram\Group\HeldPhoto;
use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('works through a day in the team group', function () {
    fakeTelegram();
    $this->travelTo('2026-12-27 08:00:00'); // 10:00 in Cairo
    $s = currentSeason();
    account('الخزنة');
    $order = farmOrder($s, 5, '40,000');
    $cow = cow($order);
    [$sameh, $sister, $third] = [linkedUser(), linkedUser(), linkedUser()];
    $sameh->update(['name' => 'سامح']);
    $sister->update(['name' => 'منى']);
    $third->update(['name' => 'خالد']);
    $this->travel(1)->minutes();
    teamGroup($sister, $sameh, $third);
    $linkedAt = now()->toImmutable();
    $later = function (int $minutes = 3): void {
        announce();
        $this->travel($minutes)->minutes();
        announce();
    };
    $newest = fn () => FinancialTransaction::orderByDesc('id')->firstOrFail();
    $later();

    // Sameh writes a payment in his own words, then a reservation with money.
    saysInGroup($sameh, 'صباح الخير يا جماعة');
    saysInGroup($sameh, 'أحمد محمد 01112345678 دفع 5000');
    tapsInGroup($sameh, 'نقدي');
    tapsInGroup($sameh, 'تأكيد');
    expect(groupText())->toStartWith('✅')->toContain('5,000 ج.م');
    $later();
    saysInGroup($sameh, 'سعيد علي 01212345678 حجز ربع ودفع 3000 كاش');
    tapsInGroup($sameh, 'تأكيد');
    $later();
    expect(Reservation::sole()->customer->name)->toBe('سعيد علي')->and(FinancialTransaction::count())->toBe(2);

    // The photo of a receipt first, then its payment.
    sendsPhotoInGroup($sameh, jpeg('receipt'));
    $this->travel(1)->minutes();
    saysInGroup($sameh, 'محمود حسن 01012345678 دفع 1000 كاش');
    tapsInGroup($sameh, 'نعم، أرفقها');
    tapsInGroup($sameh, 'تأكيد');
    expect($newest()->receipts)->toHaveCount(1);
    $later();

    // An incomplete payment, finished by a second message, with talk in between.
    saysInGroup($sameh, 'كريم دفع');
    expect(FinancialTransaction::count())->toBe(3);
    saysInGroup($sister, 'هو كريم جه النهاردة؟');
    saysInGroup($sameh, '01512345678 700 كاش');
    tapsInGroup($sameh, 'تأكيد');
    expect($newest()->amount->piasters)->toBe(70_000);
    $later();

    // A wrong amount the sister fixes on the open card, in private.
    saysInGroup($sameh, 'هاني فؤاد 01112223334 دفع 90000 كاش');
    says($sister, '/start '.OperationDraft::orderByDesc('id')->first()->reference);
    taps($sister, 'تعديل');
    taps($sister, 'المبلغ');
    says($sister, '9000');
    $later();
    expect(groupText())->toContain('9,000 ج.م');
    tapsInGroup($sameh, 'تأكيد');
    $later();

    // A wrong amount that is saved already: she corrects it from the link under the notice.
    saysInGroup($sameh, 'منصور زكي 01112223335 دفع 20000 كاش');
    tapsInGroup($sameh, 'تأكيد');
    $wrong = $newest();
    $later();
    says($sister, "/start n-correction-{$wrong->reference}");
    says($sister, 'خطأ في الكتابة');
    taps($sister, 'تعديل');
    taps($sister, 'المبلغ');
    says($sister, '2000');
    taps($sister, 'تأكيد');
    $later();
    expect($wrong->refresh()->correctedBy?->amount->piasters)->toBe(200_000)->and(groupText())->toContain('20,000')->toContain('2,000')->toContain('منى');

    // Money for a farm, started in the group and finished in private.
    saysInGroup($sameh, 'مزرعة الخير استلمت 4000 كاش');
    says($sameh, '/start '.OperationDraft::orderByDesc('id')->first()->reference);
    taps($sameh, 'مزرعة');
    taps($sameh, 'مزرعة الخير');
    taps($sameh, $order->reference);
    taps($sameh, 'تأكيد');
    expect($newest())->type->toBe(TransactionType::FarmPayment)->amount->piasters->toBe(400_000);
    $later();

    // In the panel: a price and the weight of a cow.
    $panel = ActorContext::panel($third);
    separately(fn () => app(SeasonService::class)->setSellingPrice($panel, $s->fresh(), egp('250'), null, $s->fresh()->version));
    separately(fn () => app(FarmService::class)->recordWeight($panel, $cow, WeightKg::parse('450.5'), null, $cow->fresh()->version));
    $later();

    // Talk, and photos nobody writes anything about.
    foreach (['حد كلم الجزار؟', 'الجو حر النهاردة', 'الساعة 5 نتقابل', 'خلصت مع أحمد'] as $talk) {
        saysInGroup($third, $talk);
    }
    sendsPhotoInGroup($third, jpeg('talk'), album: 'A1');
    sendsPhotoInGroup($third, jpeg('talk'), album: 'A1');
    $later();
    expect(HeldPhoto::count())->toBe(0);

    // A stranger joins. What is saved meanwhile is told when they have left.
    receive(groupUpdate(777, '', ['new_chat_members' => [['id' => 777, 'is_bot' => false, 'first_name' => 'غريب']]]));
    separately(fn () => payAs($third, customer('01099999999', 'ياسر'), '600', '2026-12-20'));
    $later();
    expect(implode(' ', groupTexts()))->not->toContain('ياسر');
    $this->artisan('telegram:check-group');
    $later();
    expect(implode(' ', groupTexts()))->toContain('ياسر');

    // Telegram is down for a while.
    Cache::put('telegram-refuses', ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']);
    separately(fn () => payAs($third, customer('01088888888', 'رامي'), '800'));
    $later();
    expect(OutboxMessage::where('status', OutboxStatus::Pending)->exists())->toBeTrue();
    Cache::forget('telegram-refuses');
    $this->travel(15)->minutes();
    app()->call([new SendTelegramOutbox, 'handle']);
    $later();
    expect(OutboxMessage::where('status', '!=', OutboxStatus::Sent)->count())->toBe(0);

    // Nobody finishes this one.
    saysInGroup($sameh, 'عماد دفع');
    $open = OperationDraft::orderByDesc('id')->first();
    $this->travel(245)->minutes();
    announce();
    expect(groupText())->toStartWith('⏰')->toContain($open->reference);

    // Ten in the evening.
    $this->travelTo('2026-12-27 20:00:10');
    announce();
    announce();
    $summary = groupText();
    $flow = reports()->cashFlow(new CashFlowFilter($s));
    expect($summary)->toStartWith('📊')->toContain('المستلم من العملاء: '.number_format($flow->customerPayments->piasters / 100).' ج.م')
        ->toContain('صافي التدفق النقدي (ليس ربحًا): '.number_format($flow->net()->piasters / 100).' ج.م')
        ->toContain('حجوزات جديدة: 1')->toContain('تصحيحات وعمليات ملغاة: 1')->toContain('بتاريخ سابق: 1')->toContain('العمليات المعلقة: 1')
        ->and(substr_count(implode("\n", groupTexts()), '📊'))->toBe(1);

    // Every saved operation is in the group exactly once.
    $saved = AuditLog::query()->where('created_at', '>=', $linkedAt)->whereNotNull('operation_id')->whereNotIn('action', NoticeLevel::NEVER_TOLD)->distinct()->pluck('operation_id');
    $told = AnnouncedOperation::query()->whereNotNull('outbox_id')->pluck('outbox_id', 'operation_id');
    expect($told->keys()->sort()->values()->all())->toBe($saved->sort()->values()->all())->and($told->unique())->toHaveCount($told->count());
    $latest = OutboxMessage::where('chat_id', TEAM_CHAT)->whereNotNull('telegram_message_id')->orderBy('id')->get()->groupBy('telegram_message_id')->map(fn ($m) => $m->last()->payload['text'] ?? '');
    foreach (FinancialTransaction::where('type', TransactionType::CustomerPayment)->whereNull('correction_of_tx_id')->get() as $tx) {
        expect($latest->filter(fn (string $text) => str_starts_with($text, '✅') && str_contains($text, $tx->reference) && ! str_contains($text, 'تصحيح')))->toHaveCount(1);
    }

    // The money is right, and nothing of the talk was kept.
    expect(app(FinanceCheck::class)->problems())->toBe([]);
    foreach (['telegram_updates', 'telegram_outbox', 'operation_drafts', 'audit_logs', 'telegram_group_cards', 'telegram_held_photos', 'failed_jobs'] as $table) {
        $rows = DB::table($table)->selectRaw("row_to_json({$table}.*)::text as row")->pluck('row')->implode("\n");
        foreach (['صباح الخير', 'جه النهاردة', 'الجزار؟', 'الجو حر', 'نتقابل', 'خلصت مع', 'غريب'] as $talk) {
            expect($rows)->not->toContain($talk);
        }
    }
    Http::assertNotSent(fn (Request $r) => ! str_starts_with($r->url(), 'https://api.telegram.org/'));
});
