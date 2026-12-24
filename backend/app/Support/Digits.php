<?php

declare(strict_types=1);

namespace App\Support;

final class Digits
{
    private const array MAP = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٫' => '.', '٬' => ',',
    ];

    /** For a number someone typed or pasted: also drops invisible direction marks and reads "،" as a comma. */
    public static function fromInput(string $s): string
    {
        return strtr(self::toAscii(mb_trim((string) preg_replace('/\p{Cf}+/u', '', mb_scrub($s, 'UTF-8')))), ['،' => ',']);
    }

    /** Arabic-Indic and Persian digits and separators become ASCII; everything else is left alone. */
    public static function toAscii(string $s): string
    {
        return strtr($s, self::MAP);
    }
}
