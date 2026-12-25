<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('lets only one of two simultaneous claims own a number', function () {
    $b = secondConnection();
    $b->beginTransaction();
    $id = $b->table('customers')->insertGetId(['name' => 'B']);
    $b->table('customer_phones')->insert(['customer_id' => $id, 'phone_e164' => '+201112345678', 'is_primary' => true]);
    withLockTimeout();
    expect(fn () => app(CustomerService::class)->create(actor(), 'A', ['01112345678']))->toThrow(ConcurrentModification::class);
    $b->commit();
    expect(fn () => app(CustomerService::class)->create(actor(), 'A', ['01112345678']))->toThrow(PhoneAlreadyRegistered::class)
        ->and(Customer::count())->toBe(1);
});
