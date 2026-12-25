<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Support\Exceptions\UserFacingException;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

trait HandlesDomainErrors
{
    /**
     * Calls a domain service. A refusal is shown on the field it is about, or as a notification, and keeps the form open.
     *
     * @template T
     *
     * @param  Closure(ActorContext): T  $call
     * @param  array<string, string>|Closure(UserFacingException): ?string  $fields  error code => field name
     * @return T
     */
    protected static function callDomain(Closure $call, string $statePath, array|Closure $fields = []): mixed
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        try {
            return $call(ActorContext::panel($user));
        } catch (UserFacingException $e) {
            $field = is_array($fields) ? $fields[$e->errorCode()] ?? null : $fields($e);
            $field ??= match ($e->errorCode()) {
                'reason_required' => 'reason',
                'blank_value', 'text_too_long' => $e->context()['field'] ?? null,
                default => null,
            };

            if ($field !== null) {
                throw ValidationException::withMessages(["{$statePath}.{$field}" => $e->userMessage()]);
            }

            Notification::make()->danger()->title($e->userMessage())->send();

            throw new Halt;
        }
    }
}
