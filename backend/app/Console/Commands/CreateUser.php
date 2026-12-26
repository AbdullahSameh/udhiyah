<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Users\UserService;
use App\Support\Exceptions\UserFacingException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('app:create-user {email} {--name=}')]
#[Description('Create a panel user. The password is asked for and never shown.')]
class CreateUser extends Command
{
    public function handle(UserService $users): int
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

        $this->line('Choose a password of at least '.UserService::MIN_PASSWORD_LENGTH.' characters. It stays hidden while you type.');
        $password = (string) $this->secret('Password');

        if (mb_strlen($password) < UserService::MIN_PASSWORD_LENGTH) {
            $this->error('This password is too short.');

            return self::FAILURE;
        }

        if (! hash_equals($password, (string) $this->secret('Confirm password'))) {
            $this->error('The two passwords are different.');

            return self::FAILURE;
        }

        try {
            $users->create(null, $name, $email, $password);
        } catch (UserFacingException $e) {
            $this->error($e->userMessage());

            return self::FAILURE;
        }
        $this->info("User {$email} was created.");

        return self::SUCCESS;
    }
}
