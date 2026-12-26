<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

/** One question of an operation. */
final readonly class DraftField
{
    /**
     * @param  bool  $required  the others aren't asked, but can be changed on the card
     * @param  array<string, mixed>  $options  limits for the choices of this kind (DraftChoices), and:
     *                                         after: fields whose change makes this answer meaningless,
     *                                         clearable: the stored value may be cleared,
     *                                         max: the longest text or highest count, min: the lowest count,
     *                                         volatile: filled in again when the record changed meanwhile,
     *                                         future: a date that is usually ahead
     */
    public function __construct(
        public string $name,
        public FieldKind $kind,
        public bool $required = true,
        public array $options = [],
    ) {}

    public function option(string $name): mixed
    {
        return $this->options[$name] ?? null;
    }
}
