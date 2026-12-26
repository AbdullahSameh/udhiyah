<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('refuses a state that does not fit its columns', function (array $values) {
    season();
    $d = draft(DraftType::CustomerPayment);
    expect(fn () => DB::table('operation_drafts')->where('id', $d->id)->update($values))->toThrow(QueryException::class, '23514');
})->with([
    'posted without a date' => [['state' => 'posted']],
    'a date without being posted' => [['posted_at' => '2027-01-01']],
    'cancelled without a date' => [['state' => 'cancelled']],
    'an unknown state' => [['state' => 'other']],
]);

it('never changes or deletes a finished draft', function (string $how) {
    season();
    $d = $how === 'posted'
        ? post(draft(DraftType::CustomerCreate, ['name' => 'علي', 'phone' => '01112345678']))
        : app(DraftService::class)->cancel(actor(), draft(DraftType::CustomerCreate), 1);

    expect(fn () => DB::table('operation_drafts')->where('id', $d->id)->update(['answers' => '{}']))->toThrow(QueryException::class, 'UD040')
        ->and(fn () => DB::table('operation_drafts')->where('id', $d->id)->delete())->toThrow(QueryException::class, 'UD040');
})->with(['posted', 'cancelled']);

it('never moves a draft to another season (A-38)', function () {
    season();
    $d = draft(DraftType::CustomerPayment);
    $other = season(2028);
    foreach ([$other->id, null] as $id) {
        expect(fn () => DB::table('operation_drafts')->where('id', $d->id)->update(['season_id' => $id]))->toThrow(QueryException::class, 'UD041');
    }
});

it('lets old messages be deleted without changing the finished drafts they started', function () {
    season();
    app(UpdateStore::class)->store(messageUpdate(1, 'x', 999));
    $update = TelegramUpdate::query()->sole();
    $d = app(DraftService::class)->open(actor(), DraftType::GroupCreate, sourceUpdateId: $update->id);
    $d = post($d);
    DB::table('telegram_updates')->where('id', $update->id)->delete();
    expect($d->fresh())->source_update_id->toBeNull()->state->toBe($d->state);
});
