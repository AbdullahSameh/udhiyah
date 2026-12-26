<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Presentation\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('User'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('email')->label(__('Email')),
                TextEntry::make('is_active')->label(__('Status'))->badge()->color(fn (User $record): string => $record->is_active ? 'success' : 'gray')
                    ->state(fn (User $record): string => Show::userStatus($record)),
                TextEntry::make('locale')->label(__('Language'))->state(fn (User $record): string => config('app.locales')[$record->locale]),
                TextEntry::make('telegram')->label(__('Telegram account'))->placeholder(__('Not linked'))
                    ->state(fn (User $record): ?string => $record->telegramLink === null ? null : Show::join($record->telegramLink->telegram_name, (string) $record->telegramLink->telegram_user_id)),
                TextEntry::make('linked_at')->label(__('Linked on'))->placeholder(__('Not linked'))
                    ->state(fn (User $record): ?string => Show::dateTime($record->telegramLink?->linked_at)),
            ]),
        ]);
    }
}
