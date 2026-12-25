<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use App\Domain\Audit\AuditService;
use App\Domain\Customers\Exceptions\CannotReleaseLastPhone;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Customers\Exceptions\PhoneLimitReached;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\DetailsEditor;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Phone\PhoneNormalizer;
use App\Support\Phone\PhoneResult;
use App\Support\Text;

final readonly class CustomerService
{
    public const int MAX_PHONES = 2;

    public const int MAX_NAME = 150;

    public function __construct(private AuditService $audit, private DetailsEditor $details) {}

    /** @param list<string> $rawPhones the first one becomes the primary number */
    public function create(ActorContext $actor, string $name, array $rawPhones, ?string $notes = null): Customer
    {
        $actor->assertActive();
        $name = Text::required($name, 'name', self::MAX_NAME);
        $notes = Text::optional($notes, 'notes', Text::MAX_NOTES);
        $phones = array_values(array_unique(array_map($this->canonical(...), $rawPhones)));

        if ($phones === []) {
            throw InvalidPhone::because(PhoneResult::EMPTY);
        }

        if (count($phones) > self::MAX_PHONES) {
            throw new PhoneLimitReached;
        }

        return Transactions::run(function () use ($actor, $name, $notes, $phones): Customer {
            array_walk($phones, $this->assertAvailable(...));
            $customer = Customer::create(['name' => $name, 'notes' => $notes]);

            foreach ($phones as $i => $e164) {
                $customer->phones()->create(['phone_e164' => $e164, 'is_primary' => $i === 0, 'created_by_user_id' => $actor->user->id]);
            }

            $this->audit->record($actor, 'customer.created', 'customer', $customer->id, after: ['name' => $name, 'phones' => $phones]);

            return $customer->refresh();
        });
    }

    public function addPhone(ActorContext $actor, Customer $customer, string $rawPhone): CustomerPhone
    {
        $actor->assertActive();
        $e164 = $this->canonical($rawPhone);

        return Transactions::run(function () use ($actor, $customer, $e164): CustomerPhone {
            $customer = $this->lock($customer->id);
            $this->assertAvailable($e164);

            if ($customer->phones()->count() >= self::MAX_PHONES) {
                throw new PhoneLimitReached;
            }

            $phone = $customer->phones()->create(['phone_e164' => $e164, 'is_primary' => false, 'created_by_user_id' => $actor->user->id]);
            $this->audit->record($actor, 'customer.phone_added', 'customer', $customer->id, after: ['phone' => $e164]);

            return $phone->refresh();
        });
    }

    public function setPrimary(ActorContext $actor, CustomerPhone $phone): void
    {
        $actor->assertActive();

        Transactions::run(function () use ($actor, $phone): void {
            $customer = $this->lock($phone->customer_id);
            $phone = $this->current($customer, $phone);

            if ($phone->is_primary) {
                return;
            }

            $old = $customer->phones()->where('is_primary', true)->sole();
            $old->update(['is_primary' => false]); // first: the database allows one primary at any moment
            $phone->update(['is_primary' => true]);
            $this->audit->record($actor, 'customer.phone_primary_set', 'customer', $customer->id,
                ['phone' => $old->phone_e164], ['phone' => $phone->phone_e164]);
        });
    }

    /** Frees the number for another customer. If it was the primary one, the other number takes its place (P-03). */
    public function releasePhone(ActorContext $actor, CustomerPhone $phone, string $reason): void
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        Transactions::run(function () use ($actor, $phone, $reason): void {
            $customer = $this->lock($phone->customer_id);
            $phone = $this->current($customer, $phone);
            $other = $customer->phones()->whereKeyNot($phone->id)->first() ?? throw new CannotReleaseLastPhone;

            $phone->delete();

            if ($phone->is_primary) {
                $other->update(['is_primary' => true]);
            }

            $customer->releasedPhones()->create([
                'phone_e164' => $phone->phone_e164,
                'was_primary' => $phone->is_primary,
                'attached_at' => $phone->created_at,
                'released_at' => now(),
                'released_by_user_id' => $actor->user->id,
                'reason' => $reason,
            ]);
            $this->audit->record($actor, 'customer.phone_released', 'customer', $customer->id, ['phone' => $phone->phone_e164], reason: $reason);
        });
    }

    public function updateNotes(ActorContext $actor, Customer $customer, ?string $notes): Customer
    {
        $actor->assertActive();
        $values = ['notes' => Text::optional($notes, 'notes', Text::MAX_NOTES)];

        return Transactions::run(fn (): Customer => $this->details->save($actor, 'customer', $this->lock($customer->id), $values));
    }

    public function rename(ActorContext $actor, Customer $customer, string $newName, string $reason): Customer
    {
        $actor->assertActive();
        $newName = Text::required($newName, 'name', self::MAX_NAME);
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $customer, $newName, $reason): Customer {
            $customer = $this->lock($customer->id);
            $before = $customer->name;

            if ($before !== $newName) {
                $customer->update(['name' => $newName]);
                $this->audit->record($actor, 'customer.renamed', 'customer', $customer->id, ['name' => $before], ['name' => $newName], $reason);
            }

            return $customer;
        });
    }

    public function findByPhone(string $raw): ?Customer
    {
        $e164 = PhoneNormalizer::normalize($raw)->e164;

        return $e164 === null ? null : CustomerPhone::query()->with('customer')->firstWhere('phone_e164', $e164)?->customer;
    }

    private function canonical(string $raw): string
    {
        $result = PhoneNormalizer::normalize($raw);

        return $result->e164 ?? throw InvalidPhone::because((string) $result->error, $raw);
    }

    private function assertAvailable(string $e164): void
    {
        $owner = CustomerPhone::query()->where('phone_e164', $e164)->value('customer_id');

        if ($owner !== null) {
            throw new PhoneAlreadyRegistered($e164, $owner);
        }
    }

    private function lock(int $customerId): Customer
    {
        return Customer::query()->lockForUpdate()->findOrFail($customerId);
    }

    /** The number as it is now, under the customer's lock. */
    private function current(Customer $customer, CustomerPhone $phone): CustomerPhone
    {
        return $customer->phones()->find($phone->id) ?? throw new StaleVersion;
    }
}
