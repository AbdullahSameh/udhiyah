<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Models\User;

final class FindHelpScreen implements Screen
{
    public function show(User $user, int $id, int $page): Message
    {
        return new Message(__('Send a customer number, a name or a reference. RES-0107 and TX-0231 work too.'), [[Button::menu()]]);
    }
}
