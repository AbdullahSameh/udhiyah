<?php

declare(strict_types=1);

namespace App\Support;

final class ArabicText
{
    private const array SAME_LETTER = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي'];

    /** Only for asking "is this the same name?" (A-8). Never store or show the result. */
    public static function normalizeForComparison(string $name): string
    {
        // Tatweel, diacritics and invisible marks.
        $letters = (string) preg_replace('/[\x{0640}\x{064B}-\x{0652}\x{0670}\p{Cf}]+/u', '', mb_scrub($name, 'UTF-8'));

        return strtr(mb_strtolower(mb_trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $letters))), self::SAME_LETTER);
    }

    /** The same comparison for a database column, for searching. */
    public static function sqlForComparison(string $column): string
    {
        return "translate(lower(regexp_replace({$column}, '[\u{0640}\u{064B}-\u{0652}\u{0670}]', '', 'g')), '"
            .implode('', array_keys(self::SAME_LETTER))."', '".implode('', self::SAME_LETTER)."')";
    }
}
