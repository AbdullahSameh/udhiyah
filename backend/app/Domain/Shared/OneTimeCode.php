<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** A short code somebody types or opens in Telegram. It is shown once; only its hash is stored. */
final class OneTimeCode
{
    public const int MINUTES = 15;

    private const int LENGTH = 8;

    /** Without 0, O, 1, I and L, which look alike. */
    private const string CHARACTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public static function new(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::CHARACTERS[random_int(0, strlen(self::CHARACTERS) - 1)];
        }

        return $code;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }
}
