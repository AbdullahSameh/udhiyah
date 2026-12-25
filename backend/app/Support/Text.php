<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\InvalidValue;

/** Names, notes and reasons as people type or paste them. */
final class Text
{
    public const int MAX_NOTES = 2000;

    /** Null when there is nothing visible in it. */
    public static function optional(?string $value, string $field, int $maxLength): ?string
    {
        $text = str_replace("\0", '', mb_scrub($value ?? '', 'UTF-8'));
        $text = (string) preg_replace('/^[\p{Z}\p{C}]+|[\p{Z}\p{C}]+$/u', '', $text);

        if (mb_strlen($text) > $maxLength) {
            throw InvalidValue::tooLong($field, $maxLength);
        }

        return $text === '' ? null : $text;
    }

    public static function required(string $value, string $field, int $maxLength): string
    {
        return self::optional($value, $field, $maxLength) ?? throw InvalidValue::blank($field);
    }
}
