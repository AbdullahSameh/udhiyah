<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

/** What a typed answer turned out to be: a value, or something to search the choices with. */
final readonly class Typed
{
    private function __construct(public mixed $value, public ?string $search) {}

    public static function value(mixed $value): self
    {
        return new self($value, null);
    }

    public static function search(string $text): self
    {
        return new self(null, $text);
    }
}
