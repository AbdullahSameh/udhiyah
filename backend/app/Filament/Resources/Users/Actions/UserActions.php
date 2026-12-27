<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Actions;

use App\Domain\Shared\ActorContext;
use App\Domain\Shared\OneTimeCode;
use App\Domain\Team\TeamGroupService;
use App\Domain\Users\TelegramLinkService;
use App\Domain\Users\UserService;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Support\DomainAction;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class UserActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [
            DomainAction::make('telegramCode', function (ActorContext $actor, array $data, User $record): void {
                self::showCode(app(TelegramLinkService::class)->issueCode($actor, $record));
            })
                ->label(__('Link Telegram'))
                ->successNotification(null) // the code is the notification
                ->visible(fn (User $record): bool => $record->is_active && $record->telegramLink === null),
            DomainAction::make('unlinkTelegram', fn (ActorContext $actor, array $data, User $record) => app(TelegramLinkService::class)->unlink($actor, $record))
                ->label(__('Remove the Telegram link'))->color('gray')->requiresConfirmation()
                ->modalDescription(fn (): string => __('The bot stops answering this account at once.').self::groupReminder())
                ->successNotificationTitle(fn (): string => __('Saved').self::groupReminder())
                ->visible(fn (User $record): bool => $record->telegramLink !== null),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, User $record) => app(UserService::class)
                ->updateDetails($actor, $record, $data['name'], $data['email']), UserForm::ERROR_FIELDS)
                ->label(__('Edit'))->color('gray')
                ->fillForm(fn (User $record): array => $record->only(['name', 'email']))
                ->schema(UserForm::details()),
            DomainAction::make('setPassword', fn (ActorContext $actor, array $data, User $record) => app(UserService::class)
                ->setPassword($actor, $record, $data['password']), UserForm::ERROR_FIELDS)
                ->label(__('Set a new password'))->color('gray')
                ->schema([UserForm::password()]),
            self::activation('deactivate', false)->label(__('Deactivate'))->color('danger')
                ->modalDescription(fn (): string => __('This person can no longer use the panel or the bot. What they recorded stays.').self::groupReminder())
                ->successNotificationTitle(fn (): string => __('Saved').self::groupReminder()),
            self::activation('activate', true)->label(__('Activate')),
        ];
    }

    private static function activation(string $name, bool $active): Action
    {
        return DomainAction::make($name, fn (ActorContext $actor, array $data, User $record) => app(UserService::class)->setActive($actor, $record, $active))
            ->requiresConfirmation()
            ->visible(fn (User $record): bool => $record->is_active !== $active && ($active || $record->id !== auth()->id()));
    }

    /** Telegram keeps showing the group to them, and the bot can't remove anyone. */
    private static function groupReminder(): string
    {
        return app(TeamGroupService::class)->get()->chat_id === null ? '' : '. '.__('Remove them from the Telegram group too.');
    }

    private static function showCode(string $code): void
    {
        $bot = config()->string('telegram.username');
        $lines = [
            __('Send this link to the user. It works once, for :minutes minutes:', ['minutes' => OneTimeCode::MINUTES]),
            ...($bot === '' ? [] : ["https://t.me/{$bot}?start={$code}"]),
            __('Or send this to the bot: :command', ['command' => "/start {$code}"]),
        ];

        Notification::make()->success()->persistent()->title(__('Link Telegram'))
            ->body(implode('<br>', array_map(e(...), $lines)))->send();
    }
}
