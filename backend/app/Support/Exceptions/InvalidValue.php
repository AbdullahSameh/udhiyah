<?php

declare(strict_types=1);

namespace App\Support\Exceptions;

final class InvalidValue extends UserFacingException
{
    private string $errorCode = 'invalid_money';

    /** @var array<string, string|int> */
    private array $context = [];

    public static function money(string $value): self
    {
        return self::make('invalid_money', ['value' => $value]);
    }

    public static function share(string $value): self
    {
        return self::make('invalid_share', ['value' => $value]);
    }

    public static function weight(string $value): self
    {
        return self::make('invalid_weight', ['value' => $value]);
    }

    public static function date(string $value): self
    {
        return self::make('invalid_date', ['value' => $value]);
    }

    public static function email(string $value): self
    {
        return self::make('invalid_email', ['value' => $value]);
    }

    public static function count(int|string $value, int $max): self
    {
        return self::make('invalid_count', ['value' => $value, 'max' => $max]);
    }

    public static function blank(string $field): self
    {
        return self::make('blank_value', ['field' => $field]);
    }

    public static function tooLong(string $field, int $max): self
    {
        return self::make('text_too_long', ['field' => $field, 'max' => $max]);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function context(): array
    {
        return $this->context;
    }

    /** @param array<string, string|int> $context */
    private static function make(string $code, array $context): self
    {
        $e = new self($code);
        $e->errorCode = $code;
        $e->context = $context;

        return $e;
    }
}
