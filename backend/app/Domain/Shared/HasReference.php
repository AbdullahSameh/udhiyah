<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Support\Digits;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * A readable reference such as CUS-0042, computed from the id and never stored (A-9).
 *
 * @mixin Model
 *
 * @property-read string $reference
 */
trait HasReference
{
    abstract protected static function referencePrefix(): string;

    /** Accepts any letter case, missing zeros, a space for the dash and Arabic digits. */
    public static function findByReference(string $input): ?static
    {
        $pattern = '/^'.static::referencePrefix().'\s*[- ]\s*0*([1-9]\d{0,17})$/Di';

        if (preg_match($pattern, Digits::fromInput($input), $m) !== 1) {
            return null;
        }

        return static::query()->find((int) $m[1]);
    }

    /** @return Attribute<non-falsy-string, never> */
    protected function reference(): Attribute
    {
        return Attribute::get(fn (): string => sprintf('%s-%04d', static::referencePrefix(), $this->getKey()));
    }
}
