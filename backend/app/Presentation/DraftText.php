<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\CustomerAnswer;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmOwner;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupMember;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Support\Money;
use App\Support\Phone\PhoneNormalizer;
use Illuminate\Database\Eloquent\Model;

/** The words for operations that aren't saved yet, in the bot and in the panel. */
final class DraftText
{
    private const array RECORDS = [
        FieldKind::OwnPhone->value => CustomerPhone::class,
        FieldKind::Season->value => Season::class,
        FieldKind::Reservation->value => Reservation::class,
        FieldKind::Group->value => CowGroup::class,
        FieldKind::Member->value => GroupMember::class,
        FieldKind::Farm->value => Farm::class,
        FieldKind::FarmOwner->value => FarmOwner::class,
        FieldKind::FarmOrder->value => FarmOrder::class,
        FieldKind::Installment->value => FarmInstallment::class,
        FieldKind::Cow->value => Cow::class,
        FieldKind::Account->value => FinancialAccount::class,
        FieldKind::Transaction->value => FinancialTransaction::class,
        FieldKind::Allocation->value => PaymentAllocation::class,
    ];

    /** Null: nobody said yet what kind of operation it is. */
    public static function type(?DraftType $type): string
    {
        return match ($type) {
            null => __('Kind not known yet'),
            DraftType::CustomerPayment => __('Payment received'),
            DraftType::Reservation => __('New reservation'),
            DraftType::FarmPayment => __('Farm payment'),
            DraftType::OtherOutflow => __('Expense'),
            DraftType::Transfer => __('Transfer between accounts'),
            DraftType::Refund => __('Refund'),
            DraftType::KeptAmount => __('Set the amount kept'),
            DraftType::MoveMoney => __('Move money'),
            DraftType::Allocate => __('Put it on a reservation or order'),
            DraftType::VoidAllocation => __('Take the money off'),
            DraftType::Correction => __('Correct a transaction'),
            DraftType::Reversal => __('Reverse a transaction'),
            DraftType::AttachReceipt => __('Attach a receipt'),
            DraftType::ReservationShare => __('Change share'),
            DraftType::ReservationDetails => __('Edit reservation details'),
            DraftType::ReservationCancel => __('Cancel reservation'),
            DraftType::CustomerCreate => __('New customer'),
            DraftType::CustomerRename => __('Rename the customer'),
            DraftType::CustomerAddPhone => __('Add a number'),
            DraftType::CustomerPrimaryPhone => __('Change the main number'),
            DraftType::CustomerReleasePhone => __('Remove number'),
            DraftType::CustomerNotes => __('Customer notes'),
            DraftType::GroupCreate => __('New group'),
            DraftType::GroupAddMember => __('Add a reservation to a group'),
            DraftType::GroupRemoveMember => __('Remove from the group'),
            DraftType::GroupMoveMember => __('Move to another group'),
            DraftType::GroupReplaceMember => __('Replace a member'),
            DraftType::GroupAssignCow => __('Assign a cow'),
            DraftType::GroupUnassignCow => __('Take the cow away'),
            DraftType::GroupClose => __('Close group'),
            DraftType::GroupReopen => __('Reopen group'),
            DraftType::FarmCreate => __('New farm'),
            DraftType::FarmOrder => __('New farm order'),
            DraftType::FarmOrderCount => __('Change the agreed number'),
            DraftType::InstallmentAdd => __('Plan an installment'),
            DraftType::InstallmentEdit => __('Edit the installment'),
            DraftType::InstallmentRemove => __('Remove the installment'),
            DraftType::CowRegister => __('Register a cow'),
            DraftType::CowTag => __('Set tag number'),
            DraftType::CowWeight => __('Record weight'),
            DraftType::CowRemove => __('Remove cow'),
            DraftType::SellingPrice => __('Selling price per kg'),
            DraftType::SlaughterFee => __('Slaughtering fee per cow'),
            DraftType::FarmPrice => __('Farm price per kg'),
        };
    }

    /** Who or how much, to tell two unfinished operations apart. */
    public static function about(OperationDraft $draft): ?string
    {
        $given = $draft->given();
        $customer = $given->customer('payer') ?? $given->customer('customer');
        $name = $customer === null ? null : ($customer->name ?? $customer->phones[0] ?? Customer::query()->find($customer->id)?->name);
        $amount = $given->int('amount');
        $parts = array_filter([$name, $amount === null ? null : Show::money(Money::fromPiasters($amount))]);

        return $parts === [] ? ($draft->source_text === null ? null : mb_strimwidth($draft->source_text, 0, 40, '…')) : implode(', ', $parts);
    }

    /** For the team group: never a phone number or what someone wrote. */
    public static function nameAndAmount(OperationDraft $draft): ?string
    {
        $given = $draft->given();
        $customer = $given->customer('payer') ?? $given->customer('customer');
        $name = $customer === null ? null : ($customer->name ?? Customer::query()->find($customer->id)?->name);
        $amount = $given->int('amount');
        $parts = array_filter([$name, $amount === null ? null : Show::money(Money::fromPiasters($amount))]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    public static function state(DraftState $state): string
    {
        return match ($state) {
            DraftState::Pending => __('Something is missing'),
            DraftState::NeedsReview => __('Ready to confirm'),
            DraftState::Posted => __('Saved'),
            DraftState::Cancelled => __('Cancelled'),
        };
    }

    public static function label(?DraftType $type, string $field): string
    {
        return match ($field) {
            'payer', 'customer' => __('Customer'),
            'account' => $type === DraftType::Transfer ? __('From account') : __('Account'),
            'amount' => __('Amount'),
            'method' => __('Payment method'),
            'lines' => __('What it pays for'),
            'date' => __('Date'),
            'paid_by_note' => __('Who handed it over'),
            'external_ref' => __('Number on the receipt'),
            'share' => __('Share'),
            'with_payment' => __('With a payment'),
            'beneficiary' => __('On behalf of'),
            'notes' => __('Notes'),
            'reservation' => __('Reservation'),
            'reason' => __('Reason'),
            'from' => __('From'),
            'to' => __('To'),
            'transaction' => __('Transaction'),
            'target' => __('Reservation or order'),
            'allocation' => __('Taken from'),
            'name' => __('Name'),
            'phone' => __('Mobile number'),
            'second_phone' => __('Second mobile number'),
            'group' => __('Group'),
            'member' => __('Member'),
            'other_group' => __('To the group'),
            'cow' => __('Cow'),
            'farm' => __('Farm'),
            'owner' => __('Farm owner'),
            'owner_phone' => __('Phone'),
            'location' => __('Location'),
            'count' => __('Agreed cows'),
            'order' => __('Farm order'),
            'installment' => __('Installment'),
            'due_on' => __('Due on'),
            'tag' => __('Tag number'),
            'weight' => __('Weight in kg'),
            'price' => __('Price'),
            'fee' => __('Slaughtering fee'),
            'category' => __('Kind of expense'),
            'purpose' => __('What it was for'),
            'payee' => __('Paid to'),
            'to_account' => __('To account'),
            'file' => __('Receipt'),
            'season' => __('Season'),
            default => $field,
        };
    }

    /** One line for something that can be chosen. */
    public static function choice(mixed $choice): string
    {
        return match (true) {
            $choice instanceof Customer => Show::join($choice->name, $choice->primaryPhone?->local()),
            $choice instanceof CustomerPhone => $choice->local(),
            $choice instanceof Reservation => Show::join($choice->reference, $choice->customer->name, Show::share($choice->share()), $choice->beneficiary_name),
            $choice instanceof CowGroup => Show::join($choice->reference, __('room for :share', ['share' => Show::units(app(GroupAllocationService::class)->state($choice)->availableUnits)]), $choice->activeCow?->reference),
            $choice instanceof GroupMember => Show::join($choice->reservation->customer->name, Show::share($choice->share()), $choice->reservation->reference),
            $choice instanceof FarmOrder => Show::join($choice->reference, $choice->farm->name),
            $choice instanceof FarmInstallment => Show::join(__('Installment :number', ['number' => $choice->seq]), $choice->order->reference, $choice->due_on?->toDateString(),
                $choice->planned_amount === null ? null : Show::money($choice->planned_amount)),
            $choice instanceof Cow => Show::join($choice->reference, $choice->tag, $choice->weight_kg === null ? null : Show::weight($choice->weight_kg), $choice->farm->name),
            $choice instanceof FinancialTransaction => Show::join($choice->reference, Show::transactionType($choice->type), Show::money($choice->amount), $choice->customer->name ?? $choice->farm->name ?? $choice->payee_text),
            $choice instanceof PaymentAllocation => Show::join($choice->transaction->reference, self::choice($choice->target()), Show::money($choice->amount)),
            $choice instanceof Farm, $choice instanceof FarmOwner, $choice instanceof FinancialAccount, $choice instanceof Season => $choice->name,
            $choice instanceof PaymentMethod => Show::paymentMethod($choice),
            $choice instanceof OutflowCategory => Show::outflowCategory($choice),
            default => '',
        };
    }

    /** An answer in words. Null when there is none. */
    public static function value(DraftField $field, Answers $answers): ?string
    {
        $name = $field->name;
        if ($answers->value($name) === null) {
            return null;
        }
        if ($answers->isCleared($name)) {
            return __('Nothing: the value is removed');
        }

        return match ($field->kind) {
            FieldKind::Customer => self::customer($answers->customer($name)),
            FieldKind::Phone => PhoneNormalizer::toLocal((string) $answers->text($name)),
            FieldKind::Name, FieldKind::Text, FieldKind::Reason, FieldKind::Date => $answers->text($name),
            FieldKind::Money => Show::money($answers->money($name)),
            FieldKind::MoneyOrZero => $name === 'fee' ? Show::fee($answers->money($name)) : Show::money($answers->money($name)),
            FieldKind::Weight => Show::weight($answers->weight($name)),
            FieldKind::Share => ($share = $answers->share($name)) === null ? null : Show::share($share),
            FieldKind::Count => (string) $answers->int($name),
            FieldKind::Method => ($method = $answers->method($name)) === null ? null : Show::paymentMethod($method),
            FieldKind::Category => ($category = $answers->category($name)) === null ? null : Show::outflowCategory($category),
            FieldKind::YesNo => $answers->flag($name) === true ? __('Yes') : __('No'),
            FieldKind::Target => self::choice($answers->target($name)),
            FieldKind::Lines => implode(__(', '), array_map(fn (array $line) => self::choice($line['target']), $answers->lines($name) ?? [])),
            FieldKind::File => null,
            default => self::record($field, $answers),
        };
    }

    private static function record(DraftField $field, Answers $answers): string
    {
        if ($field->kind === FieldKind::Reservation && $answers->int($field->name) === 0) {
            return __('Credit of the customer');
        }
        $value = $answers->value($field->name);

        /** @var class-string<Model> $class */
        $class = self::RECORDS[$field->kind->value];

        return is_array($value) && isset($value['name']) ? (string) $value['name'] : self::choice($answers->record($field->name, $class));
    }

    private static function customer(?CustomerAnswer $answer): ?string
    {
        if ($answer === null || ! $answer->isNew()) {
            return $answer === null ? null : self::choice(Customer::query()->with('primaryPhone')->find($answer->id));
        }

        return Show::join($answer->name, ...array_map(PhoneNormalizer::toLocal(...), $answer->phones));
    }
}
