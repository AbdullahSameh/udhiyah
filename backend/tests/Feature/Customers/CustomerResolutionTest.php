<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerResolutionService;
use App\Domain\Customers\ResolutionStatus;

beforeEach(fn () => $this->svc = app(CustomerResolutionService::class));
it('reuses the customer behind any registered number (AC-15)', function () {
    $c = customer('01112345678', 'أحمد محمد', '01012345678');
    $r = $this->svc->resolve(['+201012345678'], 'احمد محمد');
    expect($r)->status->toBe(ResolutionStatus::Matched)->nameMismatch->toBeFalse()->and($r->customer->id)->toBe($c->id)->and(Customer::count())->toBe(1);
});
it('flags a different name without renaming (AC-16)', function () {
    $c = customer('01112345678', 'أحمد محمد');
    expect($this->svc->resolve(['01112345678'], 'محمود علي')->nameMismatch)->toBeTrue()->and($c->fresh()->name)->toBe('أحمد محمد');
});
it('refuses to auto-match numbers owned by two customers (AC-16)', function () {
    $a = customer('01112345678');
    $b = customer('01012345678', 'محمود');
    $r = $this->svc->resolve(['01112345678', '01012345678'], null);
    expect($r)->status->toBe(ResolutionStatus::Conflict)->customer->toBeNull()->conflictingCustomerIds->toBe([$a->id, $b->id]);
});
it('prepares a new customer for an unknown valid number', function () {
    expect($this->svc->resolve(['011 1234 5678'], 'أحمد'))->status->toBe(ResolutionStatus::NewCustomer)->validPhones->toBe(['+201112345678'])->customer->toBeNull();
});
it('asks for a phone when none is valid; never guesses by name (AC-17)', function (array $phones) {
    customer('01112345678', 'أحمد محمد');
    expect($this->svc->resolve($phones, 'أحمد محمد'))->status->toBe(ResolutionStatus::NeedsPhone)->customer->toBeNull()->invalidInputs->toBe($phones);
})->with([[[]], [['0111234567']], [['011123456789']]]);
it('offers but never links an extra unknown number (spec §4.2 step 8)', function () {
    $c = customer('01112345678');
    expect($this->svc->resolve(['01112345678', '01012345678'], null))->status->toBe(ResolutionStatus::Matched)->unknownPhones->toBe(['+201012345678'])
        ->and($c->phones()->count())->toBe(1);
});
it('deduplicates one number written two ways (AC-11)', fn () => expect($this->svc->resolve(['01112345678', '+20 111 234 5678'], null)->validPhones)->toBe(['+201112345678']));
it('keeps valid numbers when some inputs are invalid', fn () => expect($this->svc->resolve(['0111', '01112345678'], null))->validPhones->toBe(['+201112345678'])->invalidInputs->toBe(['0111']));
it('says a customer is new when the name is known but the number is not (never by name)', function () {
    customer('01112345678', 'أحمد محمد');
    expect($this->svc->resolve(['01012345678'], 'أحمد محمد'))->status->toBe(ResolutionStatus::NewCustomer)->customer->toBeNull()->nameMismatch->toBeFalse();
});
it('sees no mismatch when no name was given', function () {
    customer('01112345678');
    expect($this->svc->resolve(['01112345678'], '  ')->nameMismatch)->toBeFalse();
});
