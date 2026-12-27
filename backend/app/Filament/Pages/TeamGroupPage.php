<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Shared\ActorContext;
use App\Domain\Shared\OneTimeCode;
use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupService;
use App\Domain\Team\TeamGroupStatus;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\NavigationGroup;
use App\Presentation\Show;
use App\Telegram\Group\TeamGroupCheck;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** The Telegram group of the team: linking it, its settings and its state. */
class TeamGroupPage extends Page
{
    protected static ?string $slug = 'team-group';

    protected static ?int $navigationSort = 20;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::Settings;
    }

    public static function getNavigationLabel(): string
    {
        return __('Team group');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Team group'))->columns(3)->components([
                TextEntry::make('title')->label(__('Name'))->placeholder(__('Not linked'))->state(fn (): ?string => self::group()->title),
                TextEntry::make('status')->label(__('Status'))->badge()
                    ->color(fn (): string => match (self::group()->status) {
                        TeamGroupStatus::Active => 'success',
                        TeamGroupStatus::Unlinked => 'gray',
                        default => 'danger',
                    })
                    ->state(fn (): string => Show::teamGroupStatus(self::group()->status)),
                TextEntry::make('linked')->label(__('Linked by'))->placeholder(__('Not linked'))
                    ->state(fn (): ?string => self::group()->linkedBy === null ? null : Show::join(self::group()->linkedBy->name, Show::dateTime(self::group()->linked_at))),
                TextEntry::make('locale')->label(__('Language'))->state(fn (): string => config('app.locales')[self::group()->locale]),
                TextEntry::make('summary_at')->label(__('Daily summary at'))->state(fn (): string => self::group()->summary_at),
                TextEntry::make('overdue_hours')->label(__('Remind about an unfinished operation after (hours)'))->state(fn (): int => self::group()->overdue_hours),
                TextEntry::make('waiting')->label(__('Messages waiting to be sent'))->state(fn (): int => self::countMessages(OutboxStatus::Pending)),
                TextEntry::make('failed')->label(__('Messages that could not be sent'))->state(fn (): int => self::countMessages(OutboxStatus::Failed)),
            ]),
            Section::make(__('How to set it up'))->components([
                TextEntry::make('steps')->hiddenLabel()->listWithLineBreaks()->state(fn (): array => [
                    '1. '.__('In @BotFather send /setprivacy, choose the bot and then Disable. If the bot is already in the group, remove it and add it again afterwards.'),
                    '2. '.__('Create a private group with the users of this system only, and hide the chat history from new members.'),
                    '3. '.__('Press “Link a group” above and open the link, or add the bot to the group and send the command there.'),
                    '4. '.__('Leave the bot an ordinary member, and write in the group under your own name.'),
                    '5. '.__('Pin the first message of the bot.'),
                ]),
            ]),
        ]);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            DomainAction::make('link', fn (ActorContext $actor) => self::showCode(app(TeamGroupService::class)->issueCode($actor)))
                ->label(__('Link a group'))
                ->successNotification(null), // the code is the notification
            DomainAction::make('settings', fn (ActorContext $actor, array $data) => app(TeamGroupService::class)
                ->updateSettings($actor, $data['locale'], $data['summary_at'], $data['overdue_hours']))
                ->label(__('Settings'))->color('gray')
                ->fillForm(fn (): array => self::group()->only(['locale', 'summary_at', 'overdue_hours']))
                ->schema([
                    Select::make('locale')->label(__('Language'))->required()->options(fn (): array => config('app.locales')),
                    TextInput::make('summary_at')->label(__('Daily summary at'))->type('time')->required()->rules(['date_format:H:i']),
                    Fields::integer('overdue_hours', __('Remind about an unfinished operation after (hours)'), 1, 72),
                ]),
            DomainAction::make('check', fn () => app(TeamGroupCheck::class)->run())
                ->label(__('Check now'))->color('gray')->successNotificationTitle(fn (): string => __('Checked'))
                ->visible(fn (): bool => self::group()->status !== TeamGroupStatus::Unlinked),
            DomainAction::make('unlink', fn (ActorContext $actor) => app(TeamGroupService::class)->unlink($actor))
                ->label(__('Unlink the group'))->color('danger')->requiresConfirmation()
                ->modalDescription(__('Nothing is posted in the group any more, and operations written there are not taken.'))
                ->visible(fn (): bool => self::group()->status !== TeamGroupStatus::Unlinked),
        ];
    }

    private static function group(): TeamGroup
    {
        return app(TeamGroupService::class)->get();
    }

    private static function countMessages(OutboxStatus $status): int
    {
        $chat = self::group()->chat_id;

        return $chat === null ? 0 : OutboxMessage::query()->where(['chat_id' => $chat, 'status' => $status])->count();
    }

    private static function showCode(string $code): void
    {
        $bot = config()->string('telegram.username');
        $lines = [
            __('Open this link to add the bot to the group. It works once, for :minutes minutes:', ['minutes' => OneTimeCode::MINUTES]),
            ...($bot === '' ? [] : ["https://t.me/{$bot}?startgroup={$code}"]),
            __('Or send this in the group: :command', ['command' => ($bot === '' ? '/start' : "/start@{$bot}")." {$code}"]),
        ];

        Notification::make()->success()->persistent()->title(__('Link a group'))
            ->body(implode('<br>', array_map(e(...), $lines)))->send();
    }
}
