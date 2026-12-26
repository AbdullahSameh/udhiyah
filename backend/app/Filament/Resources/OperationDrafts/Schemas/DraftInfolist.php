<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Schemas;

use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\Cow;
use App\Filament\Resources\CowGroups\CowGroupResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Resources\OperationDrafts\Actions\DraftActions;
use App\Filament\Resources\OperationDrafts\Tables\OperationDraftsTable;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Seasons\SeasonResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Presentation\DraftText;
use App\Presentation\Show;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DraftInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Operation'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('type')->label(__('Kind of operation'))->state(fn (OperationDraft $record): string => DraftText::type($record->type)),
                TextEntry::make('state')->label(__('Status'))->badge()->state(fn (OperationDraft $record): string => DraftText::state($record->state))->color(fn (OperationDraft $record): string => OperationDraftsTable::color($record)),
                TextEntry::make('season.name')->label(__('Season'))->placeholder('—'),
                TextEntry::make('createdBy.name')->label(__('Started by'))->helperText(fn (OperationDraft $record): ?string => Show::dateTime($record->created_at)),
                TextEntry::make('updatedBy.name')->label(__('Last changed by'))->helperText(fn (OperationDraft $record): ?string => Show::dateTime($record->updated_at)),
                self::optional('confirmed_by', __('Saved by'), fn (OperationDraft $record): ?string => $record->confirmedBy?->name)->helperText(fn (OperationDraft $record): ?string => Show::dateTime($record->posted_at)),
                self::optional('cancelled_by', __('Cancelled by'), fn (OperationDraft $record): ?string => $record->cancelled_at === null ? null : ($record->cancelledBy->name ?? __('The system, because nothing was filled in')))->helperText(fn (OperationDraft $record): ?string => Show::dateTime($record->cancelled_at)),
                self::optional('source_text', __('The message'), fn (OperationDraft $record): ?string => $record->source_text)->columnSpanFull(),
                self::optional('missing', __('Still missing'), fn (OperationDraft $record): ?string => ! $record->isOpen() ? null
                    : implode(__(', '), array_map(fn (DraftField $f) => DraftText::label($record->type, $f->name), app(DraftService::class)->missing($record))))->color('warning')->columnSpanFull(),
                // Once it is saved, the records below say what is true now.
                TextEntry::make('answers')->label(__('Answers'))->listWithLineBreaks()->columnSpanFull()->placeholder('—')
                    ->state(fn (OperationDraft $record): array => DraftActions::summary($record))->visible(fn (OperationDraft $record): bool => $record->isOpen()),
            ]),
            Section::make(__('Saved records'))->columns(3)->columnSpanFull()
                ->visible(fn (OperationDraft $record): bool => $record->result !== null)
                ->components(fn (OperationDraft $record): array => array_map(
                    fn (int $i, array $row) => TextEntry::make("record_{$i}")->label(self::label($row['type']))->state($row['reference'])->color('primary')->url(self::url($row['type'], $row['id'])),
                    array_keys($record->result['records'] ?? []), $record->result['records'] ?? [],
                )),
        ]);
    }

    /** @param Closure(OperationDraft): ?string $state */
    private static function optional(string $name, string $label, Closure $state): TextEntry
    {
        return TextEntry::make($name)->label($label)->state($state)->visible(fn (OperationDraft $record): bool => filled($state($record)));
    }

    private static function label(string $type): string
    {
        return match ($type) {
            'transaction' => __('Transaction'),
            'reservation' => __('Reservation'),
            'customer' => __('Customer'),
            'group' => __('Group'),
            'farm' => __('Farm'),
            'farm_order' => __('Farm order'),
            'cow' => __('Cow'),
            default => __('Season'),
        };
    }

    private static function url(string $type, int $id): string
    {
        return match ($type) {
            'transaction' => TransactionResource::getUrl('view', ['record' => $id]),
            'reservation' => ReservationResource::getUrl('view', ['record' => $id]),
            'customer' => CustomerResource::getUrl('view', ['record' => $id]),
            'group' => CowGroupResource::getUrl('view', ['record' => $id]),
            'farm' => FarmResource::getUrl('view', ['record' => $id]),
            'farm_order' => FarmOrderResource::getUrl('view', ['record' => $id]),
            'cow' => FarmOrderResource::getUrl('view', ['record' => Cow::query()->findOrFail($id)->farm_order_id]),
            default => SeasonResource::getUrl('view', ['record' => $id]),
        };
    }
}
