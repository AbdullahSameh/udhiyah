<?php

declare(strict_types=1);

use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\FinanceCheck;
use App\Monitoring\AlertKind;
use App\Monitoring\SystemAlert;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Changes rows behind the back of the triggers, which normally make this impossible. */
function breakRows(Closure $change): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    $change();
    DB::statement('SET LOCAL session_replication_role = origin');
}

it('finds nothing in sound data', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '1,000', [[$r, '700']]);
    payFarm(($o = farmOrder($s))->farm, $s, '500', [[$o, '400']]);
    refund($r, '100');
    app(CorrectionService::class)->reverse(actor(), pay($r->customer, $s, '50', [[$r, '50']]), 'مكرر', 'k');
    app(CorrectionService::class)->reverse(actor(), transfer($s, '50', account(), account('البنك')), 'مكرر', 'k2');
    Log::spy();

    expect(app(FinanceCheck::class)->problems())->toBe([]);
    $this->artisan('app:check-finances')->expectsOutputToContain('No problems found')->assertExitCode(0);
    Log::shouldNotHaveReceived('critical');
});

it('finds broken data', function (string $rule, Closure $break) {
    $s = season();
    $r = reservation($s, customer(name: 'اسم سري'));
    $id = $break($s, $r);
    Log::spy();

    $problems = app(FinanceCheck::class)->problems();
    expect(implode("\n", $problems))->toContain("{$rule}: ")->toContain((string) $id)->not->toContain('سري')->not->toContain('0111');
    $this->artisan('app:check-finances')->expectsOutputToContain($rule)->assertExitCode(1);
    Log::shouldHaveReceived('critical')->once();
})->with([
    'more kept than paid' => ['kept more than paid', function ($s, $r) {
        cancelReservation($r);
        breakRows(fn () => DB::table('reservations')->where('id', $r->id)->update(['kept_amount' => 100, 'kept_reason' => 'x']));

        return "RES-000{$r->id}";
    }],
    'negative credit' => ['negative credit', function ($s, $r) {
        $tx = pay($r->customer, $s, '100', [[$r, '100']]);
        breakRows(fn () => DB::table('financial_transactions')->where('id', $tx->id)->update(['amount' => 4_000]));

        return "customer {$r->customer_id}";
    }],
    'negative farm money' => ['negative unallocated farm money', function ($s) {
        $o = farmOrder($s);
        $tx = payFarm($o->farm, $s, '100', [[$o, '100']]);
        breakRows(fn () => DB::table('financial_transactions')->where('id', $tx->id)->update(['amount' => 4_000]));

        return "farm {$o->farm_id}";
    }],
    'too much allocated' => ['allocations exceed the amount', function ($s, $r) {
        $tx = pay($r->customer, $s, '100', [[$r, '100']]);
        breakRows(fn () => DB::table('payment_allocations')->where('transaction_id', $tx->id)->update(['amount' => 11_000]));

        return $tx->reference;
    }],
    'reversal of another amount' => ['reversal differs from its original', function ($s, $r) {
        $reversal = app(CorrectionService::class)->reverse(actor(), pay($r->customer, $s, '100'), 'x', 'k');
        breakRows(fn () => DB::table('financial_transactions')->where('id', $reversal->id)->update(['amount' => 9_900]));

        return $reversal->reference;
    }],
    'reversal of a transfer the same way round' => ['reversal differs from its original', function ($s) {
        $tx = transfer($s, '50', account(), account('البنك'));
        $reversal = app(CorrectionService::class)->reverse(actor(), $tx, 'x', 'k');
        breakRows(fn () => DB::table('financial_transactions')->where('id', $reversal->id)->update(['account_id' => $tx->account_id, 'to_account_id' => $tx->to_account_id]));

        return $reversal->reference;
    }],
    'reversal of other allocations' => ['reversal differs from its original', function ($s, $r) {
        $reversal = app(CorrectionService::class)->reverse(actor(), pay($r->customer, $s, '100', [[$r, '100']]), 'x', 'k');
        breakRows(fn () => DB::table('payment_allocations')->where('transaction_id', $reversal->id)->update(['amount' => 9_000]));

        return $reversal->reference;
    }],
]);

it('runs every night at 03:00 in Cairo', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $e) => str_contains((string) $e->command, 'app:check-finances'));
    expect($event->expression)->toBe('0 3 * * *')->and((string) $event->timezone)->toBe('Africa/Cairo');
});

it('posts one line a day in the team group when it finds a problem', function () {
    fakeTelegram();
    $s = currentSeason();
    teamGroup(linkedUser());
    $r = reservation($s, customer(name: 'اسم سري'));
    cancelReservation($r);
    $this->artisan('app:check-finances')->assertExitCode(0);
    $before = sentToGroup()->count();
    breakRows(fn () => DB::table('reservations')->where('id', $r->id)->update(['kept_amount' => 100, 'kept_reason' => 'x']));
    $this->artisan('app:check-finances')->assertExitCode(1);
    $this->artisan('app:check-finances')->assertExitCode(1);

    expect(sentToGroup()->count())->toBe($before + 1)->and(groupText())->toStartWith('⚠️')->toContain('1')->not->toContain($r->reference)->not->toContain('سري');
});

it('opens a technical alert, and closes it when the figures are right again', function () {
    $r = reservation(season(), customer());
    cancelReservation($r);
    $keep = fn (int $amount) => breakRows(fn () => DB::table('reservations')->where('id', $r->id)->update(['kept_amount' => $amount, 'kept_reason' => $amount === 0 ? null : 'x']));

    $keep(100);
    $this->artisan('app:check-finances')->assertFailed();
    expect(SystemAlert::sole())->kind->toBe(AlertKind::Finance)->count->toBe(1)->closed_at->toBeNull();
    $keep(0);
    $this->artisan('app:check-finances')->assertSuccessful();
    expect(SystemAlert::sole()->closed_at)->not->toBeNull();
});
