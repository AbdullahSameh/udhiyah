<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhoneHistory;
use App\Domain\Customers\CustomerService;
use App\Domain\Customers\Exceptions\CannotReleaseLastPhone;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Customers\Exceptions\PhoneLimitReached;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\StaleVersion;

beforeEach(fn () => $this->svc = app(CustomerService::class));
it('stores the canonical number as primary', function () {
    $c = $this->svc->create(actor(), 'أحمد محمد', ['011 1234 5678']);
    expect($c->phones()->sole())->phone_e164->toBe('+201112345678')->is_primary->toBeTrue()
        ->and($c->reference)->toMatch('/^CUS-\d{4,}$/')->and(AuditLog::where('action', 'customer.created')->count())->toBe(1);
});
it('finds a record by its computed reference (A-9)', function () {
    $c = customer();
    expect(Customer::findByReference($c->reference)->id)->toBe($c->id)->and(Customer::findByReference("cus-{$c->id}")->id)->toBe($c->id)
        ->and(Customer::findByReference("RES-{$c->id}"))->toBeNull()->and(Customer::findByReference('CUS-'))->toBeNull();
});
it('reuses one identity for every spelling of a number (AC-11)', function () {
    $c = customer('01112345678');
    foreach (['+201112345678', '00201112345678', '٠١١١٢٣٤٥٦٧٨'] as $variant) {
        expect(fn () => $this->svc->create(actor(), 'آخر', [$variant]))->toThrow(PhoneAlreadyRegistered::class);
    }
    expect(Customer::count())->toBe(1)->and($this->svc->findByPhone('011 1234 5678')->id)->toBe($c->id);
});
it('never attaches an existing number to another customer (AC-12)', function () {
    customer('01112345678');
    $b = customer('01012345678', 'محمود');
    expect(fn () => $this->svc->addPhone(actor(), $b, '01112345678'))->toThrow(PhoneAlreadyRegistered::class);
    expect($b->phones()->pluck('phone_e164')->all())->toBe(['+201012345678']);
});
it('finds by a secondary number and enforces two numbers, one primary (AC-13)', function () {
    $c = customer('01112345678', secondPhone: '01012345678');
    expect($this->svc->findByPhone('01012345678')->id)->toBe($c->id)
        ->and(fn () => $this->svc->addPhone(actor(), $c, '01212345678'))->toThrow(PhoneLimitReached::class);
    $this->svc->setPrimary(actor(), $c->phones()->where('phone_e164', '+201012345678')->sole());
    expect($c->phones()->where('is_primary', true)->pluck('phone_e164')->all())->toBe(['+201012345678']);
});
it('rejects invalid numbers without creating anything', function () {
    expect(fn () => $this->svc->create(actor(), 'x', ['0111234567']))->toThrow(InvalidPhone::class)->and(Customer::count())->toBe(0);
});
it('releases numbers explicitly, promoting the remaining one (P-03)', function () {
    $c = customer('01112345678', secondPhone: '01012345678');
    $this->svc->releasePhone(actor(), $c->phones()->where('is_primary', true)->sole(), 'الرقم اتغير');
    expect($c->phones()->sole())->phone_e164->toBe('+201012345678')->is_primary->toBeTrue()
        ->and(CustomerPhoneHistory::sole())->phone_e164->toBe('+201112345678')->reason->toBe('الرقم اتغير')
        ->and(fn () => $this->svc->releasePhone(actor(), $c->phones()->sole(), 'x'))->toThrow(CannotReleaseLastPhone::class);
    expect($this->svc->addPhone(actor(), customer('01212345678', 'آخر'), '01112345678')->phone_e164)->toBe('+201112345678');
});
it('renames only explicitly with a reason and audit', function () {
    $c = customer();
    expect(fn () => $this->svc->rename(actor(), $c, 'أحمد علي', ' '))->toThrow(ReasonRequired::class);
    expect($this->svc->rename(actor(), $c, 'أحمد علي', 'تصحيح الاسم')->name)->toBe('أحمد علي')
        ->and(AuditLog::where('action', 'customer.renamed')->sole()->before)->toBe(['name' => 'أحمد محمد']);
});
it('keeps one copy of a number given twice and refuses a third number', function () {
    expect($this->svc->create(actor(), 'أحمد', ['01112345678', '+20 111 234 5678'])->phones()->count())->toBe(1)
        ->and(fn () => $this->svc->create(actor(), 'محمود', ['01012345678', '01212345678', '01512345678']))->toThrow(PhoneLimitReached::class)
        ->and(fn () => $this->svc->create(actor(), 'محمود', []))->toThrow(InvalidPhone::class);
});
it('says who owns a number that is already registered', function () {
    $c = customer('01112345678');
    try {
        customer('01112345678', 'آخر');
    } catch (PhoneAlreadyRegistered $e) {
        expect($e)->e164->toBe('+201112345678')->existingCustomerId->toBe($c->id);

        return;
    }
    $this->fail('The number was accepted twice.');
});
it('refuses to act on a number someone else released meanwhile', function () {
    $c = customer('01112345678', secondPhone: '01012345678');
    $second = $c->phones()->where('is_primary', false)->sole();
    $this->svc->releasePhone(actor(), $second, 'اتغير');
    expect(fn () => $this->svc->setPrimary(actor(), $second))->toThrow(StaleVersion::class)
        ->and(fn () => $this->svc->releasePhone(actor(), $second, 'x'))->toThrow(StaleVersion::class);
});
