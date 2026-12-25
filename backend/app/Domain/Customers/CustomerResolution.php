<?php

declare(strict_types=1);

namespace App\Domain\Customers;

final readonly class CustomerResolution
{
    /**
     * @param  list<string>  $validPhones  in E.164 form, without repeats
     * @param  list<string>  $invalidInputs  as they were written
     * @param  list<string>  $unknownPhones  valid numbers nobody owns: offer to add them, never do it silently
     * @param  list<int>  $conflictingCustomerIds
     */
    public function __construct(
        public ResolutionStatus $status,
        public ?Customer $customer,
        public array $validPhones,
        public array $invalidInputs,
        public array $unknownPhones,
        public bool $nameMismatch,
        public array $conflictingCustomerIds,
    ) {}
}
