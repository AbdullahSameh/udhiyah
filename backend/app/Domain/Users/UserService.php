<?php

declare(strict_types=1);

namespace App\Domain\Users;

use App\Domain\Audit\AuditService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Domain\Users\Exceptions\CannotDeactivate;
use App\Domain\Users\Exceptions\EmailTaken;
use App\Domain\Users\Exceptions\PasswordTooObvious;
use App\Domain\Users\Exceptions\PasswordTooShort;
use App\Models\User;
use App\Support\Exceptions\InvalidValue;
use App\Support\Text;
use Illuminate\Auth\Access\AuthorizationException;

/** Everyone can manage users: there are no roles (D-30). Passwords never reach the audit log. */
final readonly class UserService
{
    /** The panel is reachable from the internet (D-45). */
    public const int MIN_PASSWORD_LENGTH = 12;

    public const int MAX_NAME = 255;

    public function __construct(private AuditService $audit) {}

    /** @param ActorContext|null $actor null only for the command that makes the first user */
    public function create(?ActorContext $actor, string $name, string $email, string $password, string $locale = 'ar'): User
    {
        $actor?->assertActive();
        $values = ['name' => Text::required($name, 'name', self::MAX_NAME), 'email' => $this->email($email), 'locale' => $locale];
        $this->assertPassword($password, $values['name'], $values['email']);

        return Transactions::run(function () use ($actor, $values, $password): User {
            $this->assertEmailFree($values['email']);
            $user = User::create([...$values, 'password' => $password]);

            $actor === null
                ? $this->audit->recordSystem('user.created', 'user', $user->id, $values)
                : $this->audit->record($actor, 'user.created', 'user', $user->id, after: $values);

            return $user->refresh();
        });
    }

    public function updateDetails(ActorContext $actor, User $user, string $name, string $email): User
    {
        $actor->assertActive();
        $values = ['name' => Text::required($name, 'name', self::MAX_NAME), 'email' => $this->email($email)];

        return Transactions::run(function () use ($actor, $user, $values): User {
            $user = $this->lock($user);
            $this->assertEmailFree($values['email'], $user->id);
            $before = $user->only(array_keys($values));

            if ($before !== $values) {
                $user->update($values);
                $this->audit->record($actor, 'user.updated', 'user', $user->id, $before, $values);
            }

            return $user;
        });
    }

    public function setPassword(ActorContext $actor, User $user, string $password): void
    {
        $actor->assertActive();
        $this->assertPassword($password, $user->name, $user->email);

        Transactions::run(function () use ($actor, $user, $password): void {
            $user = $this->lock($user);
            $user->update(['password' => $password]);
            $this->audit->record($actor, 'user.password_set', 'user', $user->id);
        });
    }

    /** Nobody can deactivate themselves, so an active user always remains. */
    public function setActive(ActorContext $actor, User $user, bool $active): User
    {
        $actor->assertActive();

        if (! $active && $user->id === $actor->user->id) {
            throw new CannotDeactivate;
        }

        return Transactions::run(function () use ($actor, $user, $active): User {
            // Both rows, in one order: two people may be deactivating each other.
            $users = User::query()->whereKey([$actor->user->id, $user->id])->orderBy('id')->lockForUpdate()->get();
            $users->findOrFail($actor->user->id)->is_active || throw new AuthorizationException;
            $user = $users->findOrFail($user->id);

            if ($user->is_active !== $active) {
                $user->forceFill(['is_active' => $active])->save();
                $this->audit->record($actor, $active ? 'user.activated' : 'user.deactivated', 'user', $user->id);
            }

            return $user;
        });
    }

    /** The language is a personal choice, so it isn't in the audit log. */
    public function setLocale(ActorContext $actor, User $user, string $locale): User
    {
        $actor->assertActive();
        $user->update(['locale' => $locale]);

        return $user;
    }

    private function email(string $email): string
    {
        $email = mb_strtolower(Text::required($email, 'email', 255));

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? throw InvalidValue::email($email) : $email;
    }

    private function assertPassword(string $password, string $name, string $email): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new PasswordTooShort(self::MIN_PASSWORD_LENGTH);
        }

        $plain = fn (string $text): string => str_replace([' ', '.', '-', '_'], '', mb_strtolower($text));

        if (in_array($plain($password), array_map($plain, [$name, $email, explode('@', $email)[0]]), true)) {
            throw new PasswordTooObvious;
        }
    }

    private function assertEmailFree(string $email, ?int $exceptId = null): void
    {
        if (User::query()->where('email', $email)->whereKeyNot($exceptId ?? 0)->exists()) {
            throw new EmailTaken;
        }
    }

    private function lock(User $user): User
    {
        return User::query()->lockForUpdate()->findOrFail($user->id);
    }
}
