<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Domain\Users\UserService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class UserForm
{
    /** Where a refusal is shown. */
    public const array ERROR_FIELDS = ['email_taken' => 'email', 'invalid_email' => 'email', 'password_too_short' => 'password', 'password_too_obvious' => 'password'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            ...self::details(),
            self::password(),
            Select::make('locale')->label(__('Language'))->required()->options(fn (): array => config('app.locales'))->default('ar'),
        ]);
    }

    /** @return list<TextInput> */
    public static function details(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(UserService::MAX_NAME),
            TextInput::make('email')->label(__('Email'))->email()->required()->maxLength(255),
        ];
    }

    public static function password(): TextInput
    {
        return TextInput::make('password')->label(__('Password'))->password()->revealable()->autocomplete('new-password')
            ->required()->minLength(UserService::MIN_PASSWORD_LENGTH)->maxLength(255);
    }
}
