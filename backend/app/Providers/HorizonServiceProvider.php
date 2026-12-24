<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /** Any active user may open Horizon (D-30). In the `local` environment it is open to everyone. */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (User $user): bool => $user->is_active);
    }
}
