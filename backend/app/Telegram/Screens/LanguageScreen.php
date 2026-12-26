<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Models\User;
use App\Telegram\Conversation\CallbackData;

final class LanguageScreen implements Screen
{
    /** Each in its own language, so everybody finds theirs. */
    private const array NAMES = ['ar' => "\u{0627}\u{0644}\u{0639}\u{0631}\u{0628}\u{064A}\u{0629}", 'en' => 'English'];

    public function show(User $user, int $id, int $page): Message
    {
        $buttons = array_map(fn (string $locale) => new Button(self::NAMES[$locale], CallbackData::language($locale)->encode()), array_keys(self::NAMES));

        return new Message(__('Choose the language of the bot and the panel.'), [...Rows::of($buttons), [Button::menu()]]);
    }
}
