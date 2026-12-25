<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use App\Support\ArabicText;
use App\Support\Phone\PhoneNormalizer;

/** Answers "which customer is this?" from phone numbers only (spec §4.2). It never writes. */
final class CustomerResolutionService
{
    /** @param list<string> $rawPhones */
    public function resolve(array $rawPhones, ?string $nameCandidate): CustomerResolution
    {
        $valid = [];
        $invalid = [];

        foreach ($rawPhones as $raw) {
            $e164 = PhoneNormalizer::normalize($raw)->e164;

            if ($e164 === null) {
                $invalid[] = $raw;
            } elseif (! in_array($e164, $valid, true)) {
                $valid[] = $e164;
            }
        }

        $owners = CustomerPhone::query()->whereIn('phone_e164', $valid)->pluck('customer_id', 'phone_e164');
        $ownerIds = $owners->unique()->sort()->values()->all();
        $customer = count($ownerIds) === 1 ? Customer::query()->findOrFail($ownerIds[0]) : null;

        return new CustomerResolution(
            status: match (true) {
                $valid === [] => ResolutionStatus::NeedsPhone,
                count($ownerIds) > 1 => ResolutionStatus::Conflict,
                $customer !== null => ResolutionStatus::Matched,
                default => ResolutionStatus::NewCustomer,
            },
            customer: $customer,
            validPhones: $valid,
            invalidInputs: $invalid,
            unknownPhones: array_values(array_filter($valid, fn (string $e164) => ! $owners->has($e164))),
            nameMismatch: $customer !== null && self::differs($nameCandidate, $customer->name),
            conflictingCustomerIds: count($ownerIds) > 1 ? $ownerIds : [],
        );
    }

    private static function differs(?string $candidate, string $name): bool
    {
        $candidate = ArabicText::normalizeForComparison($candidate ?? '');

        return $candidate !== '' && $candidate !== ArabicText::normalizeForComparison($name);
    }
}
