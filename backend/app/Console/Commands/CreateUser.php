<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('app:create-user {email} {--name=}')]
#[Description('Create a panel user. The password is asked for and never shown.')]
class CreateUser extends Command
{
    /** Relaxed until launch (D-35): raise it before the panel is reachable from the internet. */
    private const int MIN_PASSWORD_LENGTH = 8;

    public function handle(): int
    {
        $email = mb_strtolower(mb_trim((string) $this->argument('email')));
        $name = mb_trim((string) $this->option('name'));

        $validator = Validator::make(
            ['email' => $email, 'name' => $name],
            ['email' => ['required', 'email', 'max:255', 'unique:users,email'], 'name' => ['required', 'max:255']],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $this->line('Choose a password of at least '.self::MIN_PASSWORD_LENGTH.' characters. It stays hidden while you type.');
        $password = (string) $this->secret('Password');

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->error('This password is too short.');

            return self::FAILURE;
        }

        if (! hash_equals($password, (string) $this->secret('Confirm password'))) {
            $this->error('The two passwords are different.');

            return self::FAILURE;
        }

        User::create(['name' => $name, 'email' => $email, 'password' => $password]);
        $this->info("User {$email} was created.");

        return self::SUCCESS;
    }
}
