<?php

declare(strict_types=1);

namespace App\Support\Phone;

/** Either a number in E.164 form or the reason it was refused. */
final readonly class PhoneResult
{
    public const string EMPTY = 'empty';

    public const string INVALID_CHARACTERS = 'invalid_characters';

    public const string NOT_EGYPTIAN_MOBILE = 'not_egyptian_mobile';

    public function __construct(public ?string $e164, public ?string $error) {}

    /** @phpstan-assert-if-true !null $this->e164 */
    public function isValid(): bool
    {
        return $this->e164 !== null;
    }
}
