<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use Carbon\CarbonImmutable;

/** Reads a typed date, the day first. */
final class DateReader
{
    /**
     * @param  bool  $future  without a year: the next such day instead of the last one
     * @return string Y-m-d
     */
    public static function read(string $text, CarbonImmutable $today, bool $future): string
    {
        $typed = Digits::fromInput($text);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $typed, $m) === 1) {
            return self::date((int) $m[1], (int) $m[2], (int) $m[3]) ?? throw InvalidValue::date($text);
        }
        if (preg_match('/^(\d{1,2})\s*[\/.\-]\s*(\d{1,2})(?:\s*[\/.\-]\s*(\d{4}))?$/D', $typed, $m) !== 1) {
            throw InvalidValue::date($text);
        }
        if (isset($m[3])) {
            return self::date((int) $m[3], (int) $m[2], (int) $m[1]) ?? throw InvalidValue::date($text);
        }

        // 29/2 may be years away.
        for ($i = 0; $i <= 8; $i++) {
            $date = self::date($today->year + ($future ? $i : -$i), (int) $m[2], (int) $m[1]);
            if ($date !== null && ($future ? $date >= $today->toDateString() : $date <= $today->toDateString())) {
                return $date;
            }
        }

        throw InvalidValue::date($text);
    }

    private static function date(int $year, int $month, int $day): ?string
    {
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
