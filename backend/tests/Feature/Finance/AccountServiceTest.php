<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\AccountKind;
use App\Domain\Finance\AccountService;
use App\Domain\Finance\Exceptions\AccountNameTaken;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use Carbon\CarbonImmutable;

it('creates an account with an opening balance and audits it', function () {
    $a = app(AccountService::class)->create(actor(), 'بنك', AccountKind::Bank, egp('12,500.50'), CarbonImmutable::parse('2027-01-01'));

    expect($a)->opening_balance->piasters->toBe(1_250_050)->currency->toBe('EGP')->is_active->toBeTrue()
        ->and(AuditLog::where('action', 'account.created')->sole()->entity_id)->toBe($a->id);
});

it('refuses a negative opening balance (A-17)', function () {
    expect(fn () => app(AccountService::class)->create(actor(), 'بنك', AccountKind::Bank, Money::fromPiasters(-1), BusinessDate::today()))
        ->toThrow(InvalidValue::class);
});

it('changes the opening balance only with a reason and the current version', function () {
    $a = account(openingEgp: '100');
    $svc = app(AccountService::class);

    expect(fn () => $svc->setOpeningBalance(actor(), $a, egp('200'), $a->opening_balance_on, ' ', $a->version))->toThrow(ReasonRequired::class)
        ->and(fn () => $svc->setOpeningBalance(actor(), $a, egp('200'), $a->opening_balance_on, 'عد من جديد', $a->version + 1))->toThrow(StaleVersion::class)
        ->and($svc->setOpeningBalance(actor(), $a, egp('200'), $a->opening_balance_on, 'عد من جديد', $a->version)->opening_balance->piasters)->toBe(20_000);
});

it('rejects a name that is taken', function () {
    account('الخزنة');

    expect(fn () => app(AccountService::class)->create(actor(), 'الخزنة', AccountKind::Cash, egp('0'), BusinessDate::today()))->toThrow(AccountNameTaken::class);
});

it('renames, deactivates and activates an account with an audit entry each', function () {
    $svc = app(AccountService::class);
    $a = $svc->rename(actor(), account(), 'خزنة البيت', 1);
    $a = $svc->setActive(actor(), $a, false, $a->version);
    expect($a)->name->toBe('خزنة البيت')->is_active->toBeFalse();

    $a = $svc->setActive(actor(), $a, true, $a->version);
    expect($a->is_active)->toBeTrue()
        ->and(AuditLog::whereIn('action', ['account.renamed', 'account.deactivated', 'account.activated'])->orderBy('id')->pluck('action')->all())
        ->toBe(['account.renamed', 'account.deactivated', 'account.activated']);
});

it('knows the date in Cairo, not in UTC', function () {
    $this->travelTo('2027-01-01 22:30:00'); // UTC; 00:30 on 2 January in Cairo

    expect(BusinessDate::today()->toDateString())->toBe('2027-01-02');
});
