<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLogs\Schemas;

use App\Domain\Audit\AuditLog;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Presentation\AuditText;
use App\Presentation\OperationNotice;
use App\Presentation\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('What happened'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('action')->label(__('What happened'))->state(fn (AuditLog $record): string => AuditText::title($record->action)),
                TextEntry::make('created_at')->label(__('Time'))->state(fn (AuditLog $record): ?string => Show::dateTime($record->created_at)),
                TextEntry::make('who')->label(__('Who'))->state(AuditText::who(...)),
                TextEntry::make('channel')->label(__('Through'))->state(fn (AuditLog $record): string => AuditText::channel($record->channel)),
                TextEntry::make('about')->label(__('Record'))->helperText(fn (AuditLog $record): string => AuditText::kind($record->entity_type))->placeholder('—')
                    ->state(function (AuditLog $record): ?string {
                        $about = OperationNotice::record($record);

                        return $about === null ? null : OperationNotice::name($about);
                    })
                    ->color('primary')->url(fn (AuditLog $record): ?string => AuditLogResource::urlOf(OperationNotice::record($record))),
                TextEntry::make('reason')->label(__('Reason'))->placeholder('—'),
            ]),
            Section::make(__('What changed'))->columnSpanFull()
                ->visible(fn (AuditLog $record): bool => self::rows($record) !== [])
                ->components(fn (AuditLog $record): array => array_map(
                    fn (int $i, array $row) => Section::make($row['label'])->compact()->columns(2)->components([
                        TextEntry::make("before_{$i}")->label(__('Before'))->state($row['before'])->placeholder('—'),
                        TextEntry::make("after_{$i}")->label(__('After'))->state($row['after'])->placeholder('—'),
                    ]),
                    array_keys(self::rows($record)), self::rows($record),
                )),
        ]);
    }

    /** @return list<array{label: string, before: string|null, after: string|null}> */
    private static function rows(AuditLog $record): array
    {
        return AuditText::comparison($record, OperationNotice::record($record));
    }
}
