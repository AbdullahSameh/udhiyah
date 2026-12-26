<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use App\Presentation\Show;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('telegramLink'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->sortable(),
                TextColumn::make('email')->label(__('Email')),
                TextColumn::make('telegram')->label(__('Telegram account'))->placeholder(__('Not linked'))
                    ->state(fn (User $record): ?string => $record->telegramLink === null ? null : ($record->telegramLink->telegram_name ?? (string) $record->telegramLink->telegram_user_id)),
                TextColumn::make('is_active')->label(__('Status'))->badge()->color(fn (User $record): string => $record->is_active ? 'success' : 'gray')
                    ->state(fn (User $record): string => Show::userStatus($record)),
            ])
            ->recordActions([ViewAction::make()]);
    }
}
