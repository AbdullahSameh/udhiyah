<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Schemas;

use App\Domain\Farms\FarmOwner;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\Fields;
use App\Filament\Support\HandlesDomainErrors;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class FarmForm
{
    use HandlesDomainErrors;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('farm_owner_id')->label(__('Farm owner'))->required()->searchable()
                ->options(fn (): array => FarmOwner::query()->orderBy('name')->pluck('name', 'id')->all())
                ->createOptionForm(self::owner())
                ->createOptionUsing(fn (array $data, Schema $schema): int => self::callDomain(
                    fn (ActorContext $actor) => app(FarmService::class)->createOwner($actor, $data['name'], $data['phone'] ?? null, $data['notes'] ?? null)->id,
                    (string) $schema->getStatePath(),
                )),
            ...self::details(),
        ]);
    }

    /** @return list<Field> */
    public static function details(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(FarmService::MAX_NAME),
            TextInput::make('location')->label(__('Location'))->maxLength(255),
            Fields::notes(),
        ];
    }

    /** @return list<Field> */
    public static function owner(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->required()->maxLength(FarmService::MAX_NAME),
            Fields::phone('phone', __('Phone'))->maxLength(30),
            Fields::notes(),
        ];
    }
}
