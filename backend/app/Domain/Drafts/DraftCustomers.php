<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerResolutionService;
use App\Domain\Customers\CustomerService;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Customers\Exceptions\PhoneLimitReached;
use App\Domain\Customers\ResolutionStatus;
use App\Domain\Drafts\Exceptions\CustomerNowRegistered;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Shared\ActorContext;
use App\Support\Phone\PhoneNormalizer;
use App\Support\Phone\PhoneResult;
use App\Support\Text;

/** Finds the customer a draft means by phone number only (spec §4.2), and creates a new one when the draft is saved. */
final readonly class DraftCustomers
{
    public function __construct(private CustomerResolutionService $resolver, private CustomerService $customers) {}

    /**
     * Takes an id, a typed number, name or reference, or {id} / {phones, name, both}, and returns what is stored.
     *
     * @return array<string, mixed>
     */
    public function read(mixed $input, ?CustomerAnswer $current, bool $existingOnly): array
    {
        if (is_string($input)) {
            $input = $this->typed($input, $current);
        }
        if (is_int($input)) {
            $input = ['id' => $input];
        }
        if (! is_array($input)) {
            throw new InvalidAnswer;
        }
        if (isset($input['id'])) {
            if (! is_int($input['id']) || ! Customer::query()->whereKey($input['id'])->exists()) {
                throw new InvalidAnswer;
            }

            return array_filter(array_intersect_key($input, array_flip(['id', 'given_name', 'extra_phones'])));
        }

        return $this->resolved($input, $existingOnly);
    }

    /** The customer who has the numbers now, also for one that was new when the answer was given. */
    public function known(CustomerAnswer $answer): ?Customer
    {
        return $answer->id === null
            ? $this->resolver->resolve($answer->phones, $answer->name)->customer
            : Customer::query()->find($answer->id);
    }

    /** Creates the customer, unless someone registered the number meanwhile. */
    public function settle(ActorContext $actor, CustomerAnswer $answer): Customer
    {
        if ($answer->id !== null) {
            return Customer::query()->findOrFail($answer->id);
        }

        return $this->registered($answer) ?? $this->create($actor, $answer);
    }

    private function create(ActorContext $actor, CustomerAnswer $answer): Customer
    {
        try {
            return $this->customers->create($actor, (string) $answer->name, $answer->phones);
        } catch (PhoneAlreadyRegistered $e) {
            return $this->registered($answer) ?? throw $e; // at this very moment, by someone else
        }
    }

    private function registered(CustomerAnswer $answer): ?Customer
    {
        $now = $this->resolver->resolve($answer->phones, $answer->name);
        if ($now->status === ResolutionStatus::NewCustomer) {
            return null;
        }

        return $now->customer !== null && ! $now->nameMismatch ? $now->customer : throw new CustomerNowRegistered;
    }

    /** @return array<string, mixed>|int */
    private function typed(string $text, ?CustomerAnswer $current): array|int
    {
        $byReference = Customer::findByReference($text);
        if ($byReference !== null) {
            return $byReference->id;
        }
        $known = ['phones' => $current->phones ?? [], 'name' => $current?->name, 'both' => $current->both ?? false];

        return preg_match('/\p{L}/u', $text) === 1 ? [...$known, 'name' => $text] : [...$known, 'phones' => [$text], 'both' => false];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolved(array $input, bool $existingOnly): array
    {
        $name = Text::optional($input['name'] ?? null, 'name', CustomerService::MAX_NAME);
        $phones = [];
        foreach ($input['phones'] ?? [] as $raw) {
            $phone = PhoneNormalizer::normalize((string) $raw);
            $phones[] = $phone->e164 ?? throw InvalidPhone::because((string) $phone->error, (string) $raw);
        }
        $phones = array_values(array_unique($phones));
        if (count($phones) > CustomerService::MAX_PHONES) {
            throw new PhoneLimitReached;
        }

        $found = $this->resolver->resolve($phones, $name);
        if ($found->customer !== null) {
            return array_filter(['id' => $found->customer->id, 'given_name' => $found->nameMismatch ? $name : null, 'extra_phones' => $found->unknownPhones]);
        }
        if ($existingOnly && $found->status !== ResolutionStatus::Conflict) {
            throw new InvalidAnswer;
        }
        if ($phones === [] && $name === null) {
            throw InvalidPhone::because(PhoneResult::EMPTY);
        }
        $both = count($phones) > 1 && ($input['both'] ?? false) === true;

        return array_filter(['name' => $name, 'phones' => $phones, 'both' => $both, 'ask' => match (true) {
            $phones === [] => CustomerAnswer::ASK_PHONE,
            $found->status === ResolutionStatus::Conflict => CustomerAnswer::ASK_WHICH,
            count($phones) > 1 && ! $both => CustomerAnswer::ASK_PHONES,
            $name === null => CustomerAnswer::ASK_NAME,
            default => null,
        }]);
    }
}
