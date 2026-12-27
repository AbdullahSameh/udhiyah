<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

/** The list that Telegram shows beside the text field, in both languages. */
final readonly class BotCommands
{
    private const array COMMANDS = ['menu' => 'Menu', 'pending' => 'Unfinished operations', 'reports' => 'Reports', 'language' => 'Language', 'cancel' => 'Stop answering the question'];

    public function __construct(private TelegramClient $telegram) {}

    public function publish(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->telegram->call('setMyCommands', [
                ...($locale === 'en' ? ['language_code' => 'en'] : []),
                'commands' => array_map(fn (string $name, string $text) => ['command' => $name, 'description' => __($text, locale: $locale)], array_keys(self::COMMANDS), self::COMMANDS),
            ]);
        }
    }
}
