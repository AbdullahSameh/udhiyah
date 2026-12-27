<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Users\Exceptions\CannotDeactivate;
use App\Domain\Users\Exceptions\EmailTaken;
use App\Domain\Users\Exceptions\PasswordTooObvious;
use App\Domain\Users\Exceptions\PasswordTooShort;
use App\Domain\Users\UserService;
use App\Models\User;
use App\Support\Exceptions\InvalidValue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;

function users(): UserService
{
    return app(UserService::class);
}

it('lets any user add a user, set a password and deactivate another, but not themselves (AC-54)', function () {
    $me = user();
    $new = users()->create(actor($me), 'محمود', ' Mahmoud@Example.test ', 'first-password', 'en');
    expect($new)->email->toBe('mahmoud@example.test')->locale->toBe('en')->is_active->toBeTrue();

    users()->setPassword(actor($me), $new, 'second-password');
    expect(Hash::check('second-password', $new->fresh()->password))->toBeTrue();

    expect(users()->setActive(actor($me), $new, false)->is_active)->toBeFalse()
        ->and(users()->setActive(actor($me), $new, true)->is_active)->toBeTrue()
        ->and(fn () => users()->setActive(actor($me), $me, false))->toThrow(CannotDeactivate::class)
        ->and($me->fresh()->is_active)->toBeTrue()
        ->and(AuditLog::where('entity_type', 'user')->orderBy('id')->pluck('action')->all())->toBe(['user.created', 'user.password_set', 'user.deactivated', 'user.activated'])
        ->and(AuditLog::all()->toJson())->not->toContain('first-password')->not->toContain('second-password');
});

it('checks what is entered', function () {
    $me = actor();
    expect(fn () => users()->create($me, 'x', 'a@example.test', '1234567'))->toThrow(PasswordTooShort::class)
        ->and(fn () => users()->create($me, ' ', 'a@example.test', '123456789012'))->toThrow(InvalidValue::class)
        ->and(fn () => users()->create($me, 'x', 'no-email', '123456789012'))->toThrow(InvalidValue::class)
        ->and(fn () => users()->setPassword($me, $me->user, 'short'))->toThrow(PasswordTooShort::class)
        ->and(fn () => users()->create($me, 'x', mb_strtoupper($me->user->email), '123456789012'))->toThrow(EmailTaken::class)
        ->and(User::count())->toBe(1);
});

it('needs 12 characters', function () {
    $me = actor();
    expect(fn () => users()->create($me, 'x', 'a@example.test', 'elevenchars'))->toThrow(PasswordTooShort::class)
        ->and(users()->create($me, 'x', 'a@example.test', 'twelve-chars')->exists)->toBeTrue();
});

it('refuses the own name or email address as password', function (string $password) {
    expect(fn () => users()->create(actor(), 'Mona Abdelrahman', 'mona.abdelrahman@example.test', $password))->toThrow(PasswordTooObvious::class);

    $mona = User::factory()->create(['name' => 'Mona Abdelrahman', 'email' => 'mona.abdelrahman@example.test']);
    expect(fn () => users()->setPassword(actor(), $mona, $password))->toThrow(PasswordTooObvious::class);
})->with(['mona abdelrahman', 'MonaAbdelrahman', 'mona.abdelrahman', 'mona.abdelrahman@example.test', 'Mona_Abdel-Rahman']);

it('changes name, email and language', function () {
    $me = user();
    $u = users()->updateDetails(actor($me), $me, 'سامح', 'New@example.test');
    expect($u)->name->toBe('سامح')->email->toBe('new@example.test')
        ->and(users()->setLocale(actor($me), $me, 'en')->locale)->toBe('en')
        ->and(fn () => users()->updateDetails(actor($me), user(), 'x', 'new@example.test'))->toThrow(EmailTaken::class)
        ->and(AuditLog::where('action', 'user.updated')->sole()->after)->toBe(['name' => 'سامح', 'email' => 'new@example.test']);
});

it('refuses someone who is not active', function () {
    $off = User::factory()->create(['is_active' => false]);
    $off->forceFill(['is_active' => false])->save();
    expect(fn () => users()->create(actor($off), 'x', 'a@example.test', '123456789012'))->toThrow(AuthorizationException::class);
});
