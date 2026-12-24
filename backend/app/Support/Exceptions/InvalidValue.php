<?php

declare(strict_types=1);

namespace App\Support\Exceptions;

final class InvalidValue extends UserFacingException
{
    private string $errorCode = 'invalid_money';

    /** @var array<string, string> */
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

    public static function blank(string $field): self
    {
        return self::make('blank_value', ['field' => $field]);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function context(): array
    {
        return $this->context;
    }

    /** @param array<string, string> $context */
    private static function make(string $code, array $context): self
    {
        $e = new self($code);
        $e->errorCode = $code;
        $e->context = $context;

        return $e;
    }
}
