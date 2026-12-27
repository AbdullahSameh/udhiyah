<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLogs;

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogs\Pages\ViewAuditLog;
use App\Filament\Resources\AuditLogs\Schemas\AuditLogInfolist;
use App\Filament\Resources\AuditLogs\Tables\AuditLogsTable;
use App\Filament\Resources\CowGroups\CowGroupResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Resources\FinancialAccounts\FinancialAccountResource;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Seasons\SeasonResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\NavigationGroup;
use App\Models\User;
use App\Presentation\AuditText;
use App\Presentation\Show;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Who changed what, when and why. Nobody can change or delete an entry, not even the app. */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $slug = 'audit-log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Settings;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('audit entry');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Audit log');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof AuditLog ? Show::join(AuditText::title($record->action), Show::dateTime($record->created_at)) : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return AuditLogInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AuditLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditLogs::route('/'),
            'view' => ViewAuditLog::route('/{record}'),
        ];
    }

    /** The page of the record an entry is about, when it has one. */
    public static function urlOf(?Model $record): ?string
    {
        return match (true) {
            $record instanceof FinancialTransaction => TransactionResource::getUrl('view', ['record' => $record]),
            $record instanceof Reservation => ReservationResource::getUrl('view', ['record' => $record]),
            $record instanceof Customer => CustomerResource::getUrl('view', ['record' => $record]),
            $record instanceof CowGroup => CowGroupResource::getUrl('view', ['record' => $record]),
            $record instanceof Farm => FarmResource::getUrl('view', ['record' => $record]),
            $record instanceof FarmOrder => FarmOrderResource::getUrl('view', ['record' => $record]),
            $record instanceof Cow, $record instanceof FarmInstallment => FarmOrderResource::getUrl('view', ['record' => $record->farm_order_id]),
            $record instanceof Season => SeasonResource::getUrl('view', ['record' => $record]),
            $record instanceof FinancialAccount => FinancialAccountResource::getUrl('view', ['record' => $record]),
            $record instanceof User => UserResource::getUrl('view', ['record' => $record]),
            default => null,
        };
    }
}
