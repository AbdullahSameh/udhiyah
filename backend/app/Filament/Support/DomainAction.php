<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Shared\ActorContext;
use App\Support\Exceptions\UserFacingException;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

/** A button that changes something through a domain service. */
final class DomainAction
{
    use HandlesDomainErrors;

    public const string CHANGED_EVENT = 'domain-data-changed';

    /**
     * @param  Closure(ActorContext, array<string, mixed>, mixed): mixed  $call  receives who acts, the form data and the record
     * @param  array<string, string>|Closure(UserFacingException): ?string  $errorFields  error code => form field
     */
    public static function make(string $name, Closure $call, array|Closure $errorFields = []): Action
    {
        return Action::make($name)
            ->action(function (array $data, ?Schema $schema, ?Model $record, Component $livewire) use ($call, $errorFields): void {
                self::callDomain(
                    fn (ActorContext $actor) => $call($actor, $data, $record),
                    (string) $schema?->getStatePath(),
                    $errorFields,
                );

                if ($livewire instanceof ViewRecord) {
                    $livewire->getRecord()->refresh();
                }

                $livewire->dispatch(self::CHANGED_EVENT);
            })
            // Not "Submit" and "Cancel": in a window that cancels a reservation, "Cancel" would mean two things.
            ->modalSubmitActionLabel(fn (Action $action): string|Htmlable|null => $action->getLabel())
            ->modalCancelActionLabel(fn (): string => __('Back'))
            ->successNotificationTitle(fn (): string => __('Saved'));
    }
}
