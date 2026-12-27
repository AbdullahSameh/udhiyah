<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\FinanceCheck;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Receipt;
use App\Domain\Finance\ReceiptService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Filament\Resources\OperationDrafts\Pages\ViewOperationDraft;
use App\Filament\Resources\OperationDrafts\RelationManagers\AttachmentsRelationManager;
use App\Monitoring\AlertKind;
use App\Monitoring\Alerts;
use App\Monitoring\SystemAlert;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

const PAID_IN_CHAT = 'أحمد محمد 01112345678 دفع 5,000 كاش';

beforeEach(function () {
    fakeTelegram();
    Storage::fake('receipts');
    $this->u = linkedUser();
    account();
    $this->s = currentSeason();
});

function cleanUp(): void
{
    test()->artisan('app:clean-up')->assertSuccessful();
}

function endSeason(Season $s): void
{
    app(SeasonService::class)->close(actor(), $s->fresh(), 'انتهى الموسم');
}

it('forgets raw messages 90 days after the season is closed (AC-72)', function () {
    sendsPhoto($this->u, jpeg(), PAID_IN_CHAT);
    taps($this->u, 'تأكيد');
    TelegramUpdate::query()->whereNotIn('id', OperationDraft::query()->select('source_update_id'))->delete(); // the press isn't about a season
    $draft = OperationDraft::sole();
    endSeason($this->s);
    $audit = AuditLog::count();

    $this->travel(89)->days();
    cleanUp();
    expect(TelegramUpdate::count())->toBe(1);

    $this->travel(2)->days();
    cleanUp();
    expect(TelegramUpdate::count())->toBe(0)
        ->and($draft->refresh())->source_update_id->toBeNull()->source_text->toBe(PAID_IN_CHAT)
        ->and(FinancialTransaction::count())->toBe(1)->and(Receipt::count())->toBe(1)->and(AuditLog::count())->toBe($audit);
    Storage::disk('receipts')->assertExists(Attachment::sole()->path);
    expect(app(FinanceCheck::class)->problems())->toBe([]);
});

it('keeps messages of an open or reopened season, and forgets the ones about nothing', function () {
    says($this->u, PAID_IN_CHAT);
    says($this->u, '/menu');
    $this->travel(91)->days();
    cleanUp();
    expect(TelegramUpdate::sole()->id)->toBe(OperationDraft::sole()->source_update_id);

    endSeason($this->s);
    $this->travel(50)->days();
    app(SeasonService::class)->reopen(actor(), $this->s->fresh(), 'تصحيح');
    $this->travel(50)->days();
    cleanUp();
    expect(TelegramUpdate::count())->toBe(1);
});

it('still opens the operation when an old notice is answered (AC-72)', function () {
    $this->travel(1)->minutes();
    teamGroup($this->u);
    $this->travel(1)->minutes();
    $r = reservation($this->s, customer());
    announce();
    separately(fn () => payAs($this->u, $r, '5,000'));
    announce();
    $notice = lastInGroup();

    $this->travel(91)->days();
    cleanUp();
    repliesInGroup($this->u, 'المبلغ غلط', $notice->refresh());
    expect(implode(' ', array_keys(groupButtons())))->toContain('تصحيح');
});

it('forgets old messages of the bot that nothing points to', function () {
    says($this->u, '/menu');
    $this->travel(91)->days();
    says($this->u, '/menu');
    $new = lastOutbox($this->u)->id;
    cleanUp();
    expect(OutboxMessage::query()->pluck('id')->all())->toBe([$new]);
});

it('deletes the photo of a cancelled operation, and says so', function () {
    sendsPhoto($this->u, jpeg(), PAID_IN_CHAT);
    $draft = OperationDraft::sole();
    app(DraftService::class)->cancel(actor(), $draft, $draft->version);
    $photo = Attachment::sole();

    $this->travel(89)->days();
    cleanUp();
    Storage::disk('receipts')->assertExists($photo->path);

    $this->travel(2)->days();
    cleanUp();
    Storage::disk('receipts')->assertMissing($photo->path);
    expect($photo->refresh()->purged_at)->not->toBeNull();
    $this->actingAs(user());
    livewire(AttachmentsRelationManager::class, ['ownerRecord' => $draft->fresh(), 'pageClass' => ViewOperationDraft::class])
        ->assertSee('حُذفت الصورة')->assertTableActionHidden('open', $photo);
    $this->get(app(ReceiptService::class)->temporaryUrl($photo))->assertNotFound();

    cleanUp(); // a second time there is nothing left to do
});

it('keeps a photo that also proves a payment or is on an open operation', function () {
    sendsPhoto($this->u, jpeg(), PAID_IN_CHAT);
    $draft = OperationDraft::sole();
    app(DraftService::class)->cancel(actor(), $draft, $draft->version);
    $proof = Attachment::sole();
    app(ReceiptService::class)->attachStored(actor(), pay(customer('01212345678'), $this->s, '5,000'), $proof);

    sendsPhoto($this->u, jpeg('other'), 'محمود حسن 01012345678 دفع 100 كاش');
    $cancelled = OperationDraft::query()->orderByDesc('id')->first();
    $shared = $cancelled->attachments()->sole();
    app(DraftService::class)->cancel(actor(), $cancelled, $cancelled->version);
    says($this->u, 'سعيد علي 01512345678 دفع 200 كاش');
    OperationDraft::query()->orderByDesc('id')->first()->attachments()->attach($shared);

    $this->travel(91)->days();
    cleanUp();
    Storage::disk('receipts')->assertExists([$proof->path, $shared->path]);
});

it('never deletes what still waits', function () {
    TelegramUpdate::query()->insert(['bot_id' => 1, 'update_id' => 900, 'kind' => 'message', 'status' => 'received', 'received_at' => now()]);
    OutboxMessage::query()->insert(['chat_id' => 1, 'operation' => 'send', 'payload' => '{}', 'dedupe_key' => 'waits', 'status' => 'pending', 'created_at' => now()]);
    $this->travel(200)->days();
    cleanUp();
    expect(TelegramUpdate::query()->where('update_id', 900)->exists())->toBeTrue()->and(OutboxMessage::query()->where('dedupe_key', 'waits')->exists())->toBeTrue();
});

it('deletes old failed jobs and problems that are over', function () {
    $job = fn (string $uuid) => DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
    $alerts = app(Alerts::class);
    $job('old');
    $alerts->report(AlertKind::Disk, true);
    $alerts->report(AlertKind::Disk, false);
    $alerts->report(AlertKind::Webhook, true);
    $this->travel(91)->days();
    $job('new');
    cleanUp();
    expect(DB::table('failed_jobs')->pluck('uuid')->all())->toBe(['new'])->and(SystemAlert::sole()->kind)->toBe(AlertKind::Webhook);
});

it('only counts with --dry-run', function () {
    sendsPhoto($this->u, jpeg(), PAID_IN_CHAT);
    $draft = OperationDraft::sole();
    app(DraftService::class)->cancel(actor(), $draft, $draft->version);
    says($this->u, '/menu');
    $this->travel(91)->days();
    $before = [TelegramUpdate::count(), OutboxMessage::count()];
    $this->artisan('app:clean-up --dry-run')->expectsOutputToContain('photos: 1')->assertSuccessful();
    expect([TelegramUpdate::count(), OutboxMessage::count()])->toBe($before)->and(Attachment::sole()->purged_at)->toBeNull();
});

it('runs every night at 04:00 in Cairo', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $e) => str_contains((string) $e->command, 'app:clean-up'));
    expect($event->expression)->toBe('0 4 * * *')->and((string) $event->timezone)->toBe('Africa/Cairo');
});
