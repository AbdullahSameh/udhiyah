<?php

declare(strict_types=1);

namespace App\Support\Phone;

use App\Support\Digits;

/** Reads Egyptian mobile numbers however they are typed. It never adds or drops a digit. */
final class PhoneNormalizer
{
    /** Written form => what replaces its first characters to give +201XXXXXXXXX. */
    private const array FORMS = [
        '/^01[0125]\d{8}$/D' => ['+20', 1],
        '/^\+201[0125]\d{8}$/D' => ['', 0],
        '/^00201[0125]\d{8}$/D' => ['+', 2],
        '/^201[0125]\d{8}$/D' => ['+', 0],
    ];

    public static function normalize(string $input): PhoneResult
    {
        $typed = Digits::fromInput($input);

        if ($typed === '') {
            return new PhoneResult(null, PhoneResult::EMPTY);
        }

        $number = (string) preg_replace('/[\s\p{Z}\p{Pd}.()]+/u', '', $typed);

        if (preg_match('/^\+?\d+$/D', $number) !== 1) {
            return new PhoneResult(null, PhoneResult::INVALID_CHARACTERS);
        }

        foreach (self::FORMS as $pattern => [$prefix, $drop]) {
            if (preg_match($pattern, $number) === 1) {
                return new PhoneResult($prefix.substr($number, $drop), null);
            }
        }

        return new PhoneResult(null, PhoneResult::NOT_EGYPTIAN_MOBILE);
    }

    /**
     * Everything in a message that could be a phone number, as written but with ASCII digits.
     * A wrong number is returned whole, so the user sees what they typed.
     *
     * @return list<string>
     */
    public static function candidatesFromText(string $text): array
    {
        $plain = (string) preg_replace('/\p{Zs}/u', ' ', Digits::fromInput($text));
        preg_match_all('/\+?\d(?:[ \-]?\d)*+/', $plain, $runs);

        return array_merge(...array_map(self::candidatesInRun(...), $runs[0]));
    }

    public static function toLocal(string $e164): string
    {
        return '0'.substr($e164, 3);
    }

    /**
     * Digits written next to each other can be one spaced number, or a number and an amount.
     *
     * @return list<string>
     */
    private static function candidatesInRun(string $run): array
    {
        $startsWithCountryCode = preg_match('/^(?:\+|00)\d{0,3}[ \-]/', $run) === 1;

        if (! $startsWithCountryCode) {
            $complete = array_filter((array) preg_split('/[ \-]/', $run), fn ($part) => self::normalize((string) $part)->isValid());

            if ($complete !== []) {
                return array_values(array_map(strval(...), $complete));
            }
        }

        $digits = strlen((string) preg_replace('/\D/', '', $run));

        return $digits >= 10 && $digits <= 14 ? [$run] : [];
    }
}
