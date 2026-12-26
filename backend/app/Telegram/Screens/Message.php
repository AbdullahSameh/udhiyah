<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

/** A plain text with rows of buttons under it. */
final readonly class Message
{
    /** What Telegram accepts. */
    public const int MAX_LENGTH = 4096;

    public string $text;

    /** @param list<list<Button>> $rows */
    public function __construct(string $text, public array $rows = [])
    {
        $this->text = self::cut($text);
    }

    public function above(string $notice): self
    {
        return new self("{$notice}\n\n{$this->text}", $this->rows);
    }

    /** @return array<string, mixed> parameters of sendMessage and editMessageText */
    public function toParams(): array
    {
        return [
            'text' => $this->text,
            'link_preview_options' => ['is_disabled' => true],
            ...($this->rows === [] ? [] : ['reply_markup' => ['inline_keyboard' => array_map(
                fn (array $row) => array_map(fn (Button $b) => ['text' => $b->label, 'callback_data' => $b->data], $row),
                $this->rows,
            )]]),
        ];
    }

    private static function cut(string $text): string
    {
        if (self::length($text) <= self::MAX_LENGTH) {
            return $text;
        }
        $kept = '';
        foreach (explode("\n", $text) as $line) {
            if (self::length("{$kept}{$line}\n…") > self::MAX_LENGTH) {
                break;
            }
            $kept .= "{$line}\n";
        }

        return "{$kept}…";
    }

    /** Telegram counts an emoji as two. */
    private static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
