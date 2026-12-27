<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogs\Pages\ViewAuditLog;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Presentation\AuditText;
use App\Presentation\OperationNotice;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->me = user();
    $this->me->update(['name' => 'منى']);
    $this->actingAs($this->me);
});

/** @param array<string, mixed> $values */
function auditEntry(string $action, string $entity = 'customer', array $values = []): AuditLog
{
    return AuditLog::create(['channel' => 'system', 'action' => $action, 'entity_type' => $entity, 'entity_id' => 1, 'created_at' => now(), ...$values]);
}

it('shows who corrected a payment, when, from what to what and why', function () {
    $s = season();
    $c = customer(name: 'أحمد');
    $this->travelTo('2026-12-27 12:04:00'); // 14:04 in Cairo
    $old = pay($c, $s, '5,000');
    $new = app(CorrectionService::class)->correct(ActorContext::panel($this->me), $old, new CustomerPaymentData($s, $c, move('500')), 'صفر زائد', 'k');
    $entry = AuditLog::query()->where('action', 'transaction.corrected')->sole();

    livewire(ListAuditLogs::class)->assertSee(['تصحيح', 'منى', $old->reference, 'صفر زائد', '2026-12-27 14:04']);
    livewire(ViewAuditLog::class, ['record' => $entry->id])
        ->assertSee(['منى', '2026-12-27 14:04', '5,000 ج.م', '500 ج.م', 'صفر زائد'])
        ->assertSeeHtml(TransactionResource::getUrl('view', ['record' => $old]));
    expect($new->amount->piasters)->toBe(50_000);
});

it('narrows the list', function () {
    $mine = auditEntry('customer.renamed', values: ['actor_user_id' => $this->me->id, 'channel' => 'panel', 'created_at' => '2026-12-20 10:00:00']);
    $bots = auditEntry('season.closed', 'season', ['actor_user_id' => user()->id, 'channel' => 'telegram', 'created_at' => '2026-12-22 10:00:00']);
    // Half past midnight in Cairo is the day before in UTC.
    $night = auditEntry('draft.cancelled', 'operation_draft', ['created_at' => '2026-12-24 22:30:00']);

    livewire(ListAuditLogs::class)->assertCanSeeTableRecords([$night, $bots, $mine], inOrder: true)
        ->filterTable('actor_user_id', $this->me->id)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$bots, $night]);
    livewire(ListAuditLogs::class)->filterTable('channel', 'telegram')->assertCanSeeTableRecords([$bots])->assertCanNotSeeTableRecords([$mine, $night]);
    livewire(ListAuditLogs::class)->filterTable('entity_type', 'season')->assertCanSeeTableRecords([$bots])->assertCanNotSeeTableRecords([$mine, $night]);
    livewire(ListAuditLogs::class)->filterTable('created_at', ['from' => '2026-12-25', 'to' => '2026-12-25'])->assertCanSeeTableRecords([$night])->assertCanNotSeeTableRecords([$mine, $bots]);
});

it('opens every action, also one it does not know or whose record is gone', function (string $locale) {
    $this->me->update(['locale' => $locale]);
    foreach ([...auditActions(), 'something.new'] as $action) {
        $entry = auditEntry($action, explode('.', $action)[0], ['before' => ['name' => 'x', 'weird' => ['a' => 1]], 'after' => ['name' => 'y', 'weird' => null]]);
        $this->get(AuditLogResource::getUrl('view', ['record' => $entry]))->assertOk();
    }
    $this->get(AuditLogResource::getUrl('index'))->assertOk();
    livewire(ViewAuditLog::class, ['record' => $entry->id])->assertSee('something.new');
})->with(['ar', 'en']);

it('opens everything a full season writes', function () {
    fullSeason();
    foreach (AuditLog::query()->pluck('id') as $id) {
        $this->get(AuditLogResource::getUrl('view', ['record' => $id]))->assertOk();
    }
});

it('names everything a full season writes in words', function () {
    fullSeason();
    app()->setLocale('ar');
    $raw = AuditLog::query()->get()->flatMap(fn (AuditLog $entry) => collect(AuditText::comparison($entry, OperationNotice::record($entry)))
        ->flatMap(fn (array $row) => [$row['label'], $row['before'], $row['after']])
        ->filter(fn (?string $text) => $text !== null && preg_match('/^[a-z]+(_[a-z]+)*$/', $text) === 1)
        ->map(fn (string $text) => "{$entry->action}: {$text}"));
    expect($raw->unique()->values()->all())->toBe([]);
});

it('says where money was moved to', function () {
    $s = season();
    $to = reservation($s, customer(name: 'سارة'));
    $entry = auditEntry('allocation.moved', 'reservation', ['after' => ['to_reservation_id' => $to->id, 'amount' => 10_000]]);
    livewire(ViewAuditLog::class, ['record' => $entry->id])->assertSee(['إلى', $to->reference, 'سارة', '100 ج.م']);
});

it('never shows the code of the team group', function () {
    linkTeamGroup($this->me);
    $entry = auditEntry('team_group.linked', 'team_group', ['after' => ['title' => 'الفريق', 'code_hash' => 'geheim', 'chat_id' => -100123]]);
    livewire(ViewAuditLog::class, ['record' => $entry->id])->assertSee('الفريق')->assertDontSee('geheim')->assertDontSee('100123');
});

it('writes nothing', function () {
    $entry = auditEntry('customer.renamed');
    expect(array_keys(AuditLogResource::getPages()))->toBe(['index', 'view'])
        ->and(livewire(ViewAuditLog::class, ['record' => $entry->id])->instance()->getCachedHeaderActions())->toBe([]);
    $table = livewire(ListAuditLogs::class)->instance()->getTable();
    expect(collect($table->getFlatActions())->keys()->all())->toBe(['view'])->and($table->getFlatBulkActions())->toBe([]);
});

it('loads a page of the list with few queries', function () {
    for ($i = 0; $i < 25; $i++) {
        auditEntry('customer.renamed', values: ['entity_id' => customer('0101234'.(5000 + $i))->id, 'actor_user_id' => $this->me->id]);
    }
    DB::enableQueryLog();
    livewire(ListAuditLogs::class)->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThan(25);
});
