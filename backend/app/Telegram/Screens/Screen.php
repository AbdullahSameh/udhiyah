<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Models\User;

/** Shows something that is saved. A screen never changes anything: its buttons open other screens or start an operation. */
interface Screen
{
    /** Null when there is nothing with this id. */
    public function show(User $user, int $id, int $page): ?Message;
}
