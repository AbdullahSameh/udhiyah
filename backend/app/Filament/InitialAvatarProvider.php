<?php

declare(strict_types=1);

namespace App\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** Draws the first letter of the name. Filament's default sends the initials to ui-avatars.com. */
final class InitialAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $name = (string) preg_replace('/^[^\p{L}\p{N}]+/u', '', Filament::getNameForDefaultAvatar($record));
        $initial = e(mb_strtoupper(mb_substr($name, 0, 1)));

        $svg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#09090b"/><text x="32" y="33" fill="#fff" font-family="sans-serif" font-size="28" text-anchor="middle" dominant-baseline="central">{$initial}</text></svg>
            SVG;

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
