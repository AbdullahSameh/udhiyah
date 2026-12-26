<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use Closure;

/** Puts buttons in rows, and long lists on pages. */
final class Rows
{
    public const int PER_PAGE = 8;

    /**
     * @param  list<Button|null>  $buttons  null: not possible now
     * @return list<list<Button>>
     */
    public static function of(array $buttons, int $perRow = 2): array
    {
        return array_chunk(array_values(array_filter($buttons)), max(1, $perRow));
    }

    /**
     * [Previous] [Next], when there are such pages.
     *
     * @param  Closure(string, int): Button  $button  gets the label and the page
     * @return list<list<Button>>
     */
    public static function pages(int $page, bool $hasMore, Closure $button): array
    {
        return self::of([$page > 0 ? $button(__('Previous'), $page - 1) : null, $hasMore ? $button(__('Next'), $page + 1) : null]);
    }
}
