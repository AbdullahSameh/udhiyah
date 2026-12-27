<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLogs\Tables;

use App\Domain\Audit\AuditLog;
use App\Domain\Shared\Channel;
use App\Models\User;
use App\Presentation\AuditText;
use App\Presentation\OperationNotice;
use App\Presentation\Show;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class AuditLogsTable
{
    private const array ENTITIES = [
        'financial_transaction', 'reservation', 'customer', 'group', 'cow', 'farm', 'farm_owner', 'farm_order', 'farm_installment', 'farm_season_price',
        'season', 'financial_account', 'user', 'team_group', 'operation_draft', 'telegram_user',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(__('Nothing here yet'))
            ->modifyQueryUsing(fn (Builder $query) => $query->afterQuery(self::load(...)))
            ->columns([
                TextColumn::make('created_at')->label(__('Time'))->state(fn (AuditLog $record): ?string => Show::dateTime($record->created_at)),
                TextColumn::make('who')->label(__('Who'))->state(fn (AuditLog $record): string => $record->getAttribute('who_name') ?? __('The system')),
                TextColumn::make('channel')->label(__('Through'))->state(fn (AuditLog $record): string => AuditText::channel($record->channel)),
                TextColumn::make('action')->label(__('What happened'))->state(fn (AuditLog $record): string => AuditText::title($record->action)),
                TextColumn::make('about')->label(__('Record'))->placeholder('—')->state(fn (AuditLog $record): ?string => $record->getAttribute('about_name'))
                    ->description(fn (AuditLog $record): string => AuditText::kind($record->entity_type)),
                TextColumn::make('reason')->label(__('Reason'))->placeholder('—')->wrap(),
            ])
            ->filters([
                SelectFilter::make('actor_user_id')->label(__('User'))->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('channel')->label(__('Through'))->options(fn (): array => collect(Channel::cases())->mapWithKeys(fn (Channel $c) => [$c->value => AuditText::channel($c->value)])->all()),
                SelectFilter::make('entity_type')->label(__('Record'))->options(fn (): array => collect(self::ENTITIES)->mapWithKeys(fn (string $e) => [$e => AuditText::kind($e)])->all()),
                Filter::make('created_at')->label(__('Date'))
                    ->schema([DatePicker::make('from')->label(__('From date')), DatePicker::make('to')->label(__('To date'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $from) => $q->where('created_at', '>=', self::day($from)))
                        ->when($data['to'] ?? null, fn (Builder $q, string $to) => $q->where('created_at', '<', self::day($to)->addDay())))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        'from' => isset($data['from']) ? __('From date').': '.$data['from'] : null,
                        'to' => isset($data['to']) ? __('To date').': '.$data['to'] : null,
                    ])),
            ])
            ->recordActions([ViewAction::make()]);
    }

    /**
     * The names of a whole page at once, instead of one query for each.
     *
     * @param  Collection<int, AuditLog>  $entries
     */
    private static function load(Collection $entries): void
    {
        $users = User::query()->whereKey($entries->pluck('actor_user_id')->filter()->unique())->pluck('name', 'id');
        $records = OperationNotice::records($entries);
        foreach ($entries as $entry) {
            $entry->setAttribute('who_name', $users->get($entry->actor_user_id));
            $entry->setAttribute('about_name', isset($records[$entry->id]) ? OperationNotice::name($records[$entry->id]) : null);
        }
    }

    /** The beginning of a day in Cairo. */
    private static function day(string $date): Carbon
    {
        return Carbon::parse($date, config()->string('app.display_timezone'))->startOfDay()->utc();
    }
}
