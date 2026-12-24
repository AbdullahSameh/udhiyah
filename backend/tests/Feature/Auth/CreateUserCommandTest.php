<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('creates an active user with a hashed password, in Arabic', function () {
    $this->artisan('app:create-user', ['email' => 'user@example.test', '--name' => 'أحمد'])
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-battery')
        ->assertSuccessful();
    $u = User::where('email', 'user@example.test')->sole();
    expect($u->is_active)->toBeTrue()->and($u->locale)->toBe('ar')->and(Hash::check('correct-horse-battery', $u->password))->toBeTrue();
});
it('accepts a simple password of 8 characters (D-35)', function (string $password) {
    $this->artisan('app:create-user', ['email' => 'user@example.test', '--name' => 'x'])
        ->expectsQuestion('Password', $password)->expectsQuestion('Confirm password', $password)->assertSuccessful();
    expect(Hash::check($password, User::sole()->password))->toBeTrue();
})->with(['abcdefgh', '12345678', 'كلمةالسر']);

it('says the minimum length first and refuses 7 characters at once', function () {
    $this->artisan('app:create-user', ['email' => 'x@example.test', '--name' => 'x'])
        ->expectsOutputToContain('at least 8 characters')
        ->expectsQuestion('Password', 'abcdefg')->assertFailed();
    expect(User::count())->toBe(0);
});

it('refuses a confirmation that differs from the password', function () {
    $this->artisan('app:create-user', ['email' => 'x@example.test', '--name' => 'x'])
        ->expectsQuestion('Password', 'correct-horse-battery')->expectsQuestion('Confirm password', 'correct-horse-batterY')->assertFailed();
    expect(User::count())->toBe(0);
});

it('refuses an invalid or already used email, in any letter case', function (string $email) {
    User::factory()->create(['email' => 'ahmed@example.test']);
    $this->artisan('app:create-user', ['email' => $email, '--name' => 'x'])->assertFailed();
    expect(User::count())->toBe(1);
})->with(['not-an-email', 'ahmed@example.test', ' AHMED@Example.Test ']);
