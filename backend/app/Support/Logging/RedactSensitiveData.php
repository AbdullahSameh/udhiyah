<?php

declare(strict_types=1);

namespace App\Support\Logging;

use App\Support\Digits;
use DateTimeInterface;
use JsonSerializable;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Stringable;
use Throwable;
use UnitEnum;

/** Masks long numbers (phones, wallet and account numbers) and secrets before anything is written. */
final class RedactSensitiveData implements ProcessorInterface
{
    /** Ten digits or more, with up to 3 separators between two digits. ISO dates are skipped, so times stay readable. */
    private const string LONG_NUMBER = '/(?<!\d)(?:19|20)\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?!\d)(*SKIP)(*F)'
        .'|[(+]{0,2}[0-9٠-٩۰-۹](?:[\s\-.\/()\p{Cf}]{0,3}[0-9٠-٩۰-۹]){9,}/u';

    private const string SECRET_KEY = '/(token|secret|password|api[_-]?key|authorization)/i';

    /** Telegram bot tokens, authorization headers and key=value secrets written inside a text. */
    private const array SECRET_TEXT = [
        '/\d{6,}:[A-Za-z0-9_-]{30,}/' => '[redacted]',
        '/\b(Bearer|Basic)\s+[^\s"\']+/i' => '$1 [redacted]',
        '/((?:token|secret|password|api[_-]?key)["\']?\s*[=:]\s*["\']?)[^\s"\'&,;}]+/i' => '$1[redacted]',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->text($record->message),
            context: $this->items($record->context),
            extra: $this->items($record->extra),
        );
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function items(array $items): array
    {
        foreach ($items as $key => $value) {
            $items[$key] = $this->isSecret($key, $value) ? '[redacted]' : $this->value($value);
        }

        return $items;
    }

    private function isSecret(int|string $key, mixed $value): bool
    {
        $isCount = is_int($value) && preg_match('/tokens$/i', (string) $key) === 1; // input_tokens: 1200

        return ! $isCount && preg_match(self::SECRET_KEY, (string) $key) === 1;
    }

    private function value(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => $this->text($value),
            is_int($value) => abs($value) >= 1_000_000_000 ? $this->text((string) $value) : $value,
            is_array($value) => $this->items($value),
            $value instanceof Throwable => $this->text((string) $value), // message, trace and causes
            $value instanceof DateTimeInterface, $value instanceof UnitEnum => $value,
            is_object($value) => $this->object($value),
            default => $value,
        };
    }

    /** Models, collections and DTOs would otherwise be written out in full by the log formatter. */
    private function object(object $object): mixed
    {
        if ($object instanceof Stringable && ! $object instanceof JsonSerializable) {
            return $this->text((string) $object);
        }

        try {
            return $this->value(json_decode(json_encode($object, JSON_THROW_ON_ERROR), true));
        } catch (Throwable) {
            return '['.$object::class.']';
        }
    }

    private function text(string $text): string
    {
        $text = (string) preg_replace(array_keys(self::SECRET_TEXT), array_values(self::SECRET_TEXT), mb_scrub($text, 'UTF-8'));

        return (string) preg_replace_callback(
            self::LONG_NUMBER,
            fn (array $m): string => '[number…'.substr((string) preg_replace('/\D/', '', Digits::toAscii($m[0])), -3).']',
            $text,
        );
    }
}
