<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

/** Which customer is meant: an existing one, or a new one with a name and numbers. */
final readonly class CustomerAnswer
{
    public const string ASK_PHONE = 'phone';

    public const string ASK_NAME = 'name';

    /** The numbers belong to two customers. */
    public const string ASK_WHICH = 'which';

    /** Two numbers nobody has: one of them, or both for this customer? */
    public const string ASK_PHONES = 'phones';

    /**
     * @param  list<string>  $phones  of a new customer
     * @param  string|null  $givenName  the name that was written, when the saved one differs (AC-16)
     * @param  list<string>  $extraPhones  written too, but belonging to nobody: offered later, never added silently
     * @param  string|null  $ask  what is still missing, one of the constants
     */
    public function __construct(
        public ?int $id,
        public ?string $name,
        public array $phones,
        public ?string $givenName,
        public array $extraPhones,
        public bool $both,
        public ?string $ask,
    ) {}

    /** @param array<string, mixed> $value */
    public static function fromArray(array $value): self
    {
        return new self($value['id'] ?? null, $value['name'] ?? null, $value['phones'] ?? [], $value['given_name'] ?? null,
            $value['extra_phones'] ?? [], $value['both'] ?? false, $value['ask'] ?? null);
    }

    public function isNew(): bool
    {
        return $this->id === null;
    }
}
