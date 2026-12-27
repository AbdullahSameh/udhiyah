<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Support\ArabicText;
use App\Support\Exceptions\UserFacingException;
use App\Support\Phone\PhoneNormalizer;

/** Turns a message into an operation, with everything the message says already answered. */
final readonly class IntakeService
{
    public function __construct(private MessageReader $reader, private DraftService $drafts) {}

    /**
     * @param  DraftType|null  $type  null: whatever the message says, and asked when that isn't clear
     * @param  Attachment|null  $receipt  the photo the text came with
     * @param  bool  $receiptLost  there was a photo, but it could not be fetched
     */
    public function open(ActorContext $actor, string $text, ?DraftType $type = null, ?int $sourceUpdateId = null, ?Attachment $receipt = null, bool $receiptLost = false): Read
    {
        return Transactions::run(function () use ($actor, $text, $type, $sourceUpdateId, $receipt, $receiptLost): Read {
            $type ??= $this->reader->read($text)->kind();
            $draft = $this->drafts->open($actor, $type, sourceUpdateId: $sourceUpdateId, sourceText: $text === '' ? null : $text);
            // Before the text is read: a reservation without a payment would refuse it, and the card has to say so.
            if ($receipt !== null) {
                $draft = $this->drafts->addReceipt($actor, $draft, $receipt);
            } elseif ($receiptLost) {
                $draft = $this->drafts->receiptLost($actor, $draft);
            }

            return $this->fill($actor, $draft);
        });
    }

    /** What was answered before stays. The rest is read again from the message. */
    public function chooseType(ActorContext $actor, OperationDraft $draft, DraftType $type, int $expectedVersion): Read
    {
        return Transactions::run(fn (): Read => $this->fill($actor, $this->drafts->chooseType($actor, $draft, $type, $expectedVersion)));
    }

    /**
     * True when a message gives something this operation still misses, and nothing that contradicts what it has: another
     * name, number or amount is another operation. A name alone could be anything, so it isn't enough.
     */
    public function completes(OperationDraft $draft, string $text): bool
    {
        $facts = $this->reader->read($text);
        if (! $draft->isOpen() || $facts->isQuestion || $facts->isUnclear || $facts->hasUnreadAmount || $facts->hasShortPhone || count($facts->amounts) > 1) {
            return false;
        }
        $known = $draft->type === null ? $this->said($draft) : $this->answered($draft);
        $isPayment = $draft->type === DraftType::CustomerPayment;
        if (($draft->type !== null && ! $isPayment && $draft->type !== DraftType::Reservation) || ($isPayment && ($facts->saysBooked || $facts->share !== null))) {
            return false;
        }
        $given = [
            'phones' => array_map(self::phone(...), $facts->phones),
            'amount' => ($facts->amounts[0] ?? null)?->piasters,
            'share' => $facts->share?->units(),
            'method' => $facts->method?->value,
        ];
        $new = $facts->saysPaid && $known['with_payment'] === null;
        foreach ($given as $what => $value) {
            if ($value === null || $value === []) {
                continue;
            }
            if ($known[$what] === null) {
                $new = true;
            } elseif ($what === 'phones' ? array_diff($value, $known['phones']) !== [] : $value !== $known[$what]) {
                return false;
            }
        }
        if ($known['with_payment'] === false && ($facts->saysPaid || $facts->amounts !== [] || $facts->method !== null)) {
            return false;
        }

        return ($new || ($draft->type === null && $facts->kindInGroup() !== null))
            && ($facts->name === null || $known['name'] === null || ArabicText::normalizeForComparison($facts->name) === ArabicText::normalizeForComparison($known['name']));
    }

    /** Answers what is still missing from another message. An answer that is there stays. */
    public function complete(ActorContext $actor, OperationDraft $draft, string $text, int $expectedVersion): Read
    {
        return Transactions::run(function () use ($actor, $draft, $text, $expectedVersion): Read {
            if ($draft->type === null) {
                $draft = $this->drafts->addText($actor, $draft, $text, $expectedVersion);
                $type = $this->reader->read((string) $draft->source_text)->kindInGroup();

                return $type === null ? new Read($draft, []) : $this->chooseType($actor, $draft, $type, $draft->version);
            }
            $facts = $this->reader->read($text);
            $answers = MessageAnswers::for($draft->type, $facts);
            $problems = [];
            foreach (['payer', 'customer'] as $field) {
                $current = $draft->given()->customer($field);
                if (isset($answers[$field]) && $current !== null) {
                    $answers[$field] = ['phones' => $facts->phones === [] ? $current->phones : $facts->phones, 'name' => $facts->name ?? $current->name];
                }
            }
            if ($draft->type === DraftType::Reservation) {
                $pays = $facts->saysPaid || $facts->amounts !== [] || $facts->method !== null;
                // In the order they are asked: there is no amount before there is a payment.
                $answers = [
                    'customer' => $answers['customer'] ?? null,
                    'share' => $facts->share?->units(),
                    ...($pays ? ['with_payment' => true, 'amount' => ($facts->amounts[0] ?? null)?->piasters, 'method' => $facts->method?->value] : []),
                ];
            }
            foreach (array_filter($answers, fn (mixed $value) => $value !== null) as $field => $value) {
                $isPresumed = $field === 'with_payment' && $this->isPaymentPresumed($draft);
                if ($draft->given()->has($field) && ! $isPresumed) {
                    continue;
                }
                try {
                    $draft = $this->drafts->answer($actor, $draft, [$field => $value], $expectedVersion);
                    $expectedVersion = $draft->version;
                } catch (UserFacingException $e) {
                    $problems[] = $e;
                }
            }

            return new Read($draft, $problems);
        });
    }

    /** "No payment" was never answered: it was only concluded, because the message didn't mention money. */
    private function isPaymentPresumed(OperationDraft $draft): bool
    {
        $facts = $this->reader->read((string) $draft->source_text);

        return $draft->given()->flag('with_payment') === false && $draft->source_text !== null && ! $facts->saysPaid && $facts->amounts === [];
    }

    /** @return array{phones: list<string>|null, name: string|null, amount: int|null, share: int|null, method: string|null, with_payment: bool|null} */
    private function said(OperationDraft $draft): array
    {
        $facts = $this->reader->read((string) $draft->source_text);

        return [
            'phones' => $facts->phones === [] ? null : array_map(self::phone(...), $facts->phones),
            'name' => $facts->name,
            'amount' => ($facts->amounts[0] ?? null)?->piasters,
            'share' => $facts->share?->units(),
            'method' => $facts->method?->value,
            'with_payment' => null,
        ];
    }

    /** @return array{phones: list<string>|null, name: string|null, amount: int|null, share: int|null, method: string|null, with_payment: bool|null} */
    private function answered(OperationDraft $draft): array
    {
        $given = $draft->given();
        $field = $draft->type === DraftType::Reservation ? 'customer' : 'payer';
        $customer = $given->customer($field);
        $saved = $customer?->id === null ? null : Customer::query()->with('phones')->find($customer->id);

        return [
            'phones' => $given->has($field) ? array_values($saved?->phones->pluck('phone_e164')->all() ?? $customer->phones ?? []) : null,
            'name' => $saved->name ?? $customer?->name,
            'amount' => $given->int('amount'),
            'share' => $given->int('share'),
            'method' => $given->text('method'),
            'with_payment' => $draft->type === DraftType::Reservation ? ($this->isPaymentPresumed($draft) ? null : $given->flag('with_payment')) : true,
        ];
    }

    private static function phone(string $written): string
    {
        return PhoneNormalizer::normalize($written)->e164 ?? $written;
    }

    private function fill(ActorContext $actor, OperationDraft $draft): Read
    {
        $problems = [];
        if ($draft->type !== null && $draft->source_text !== null) {
            foreach (MessageAnswers::for($draft->type, $this->reader->read($draft->source_text)) as $field => $value) {
                if ($draft->given()->has($field)) {
                    continue;
                }
                try {
                    $draft = $this->drafts->answer($actor, $draft, [$field => $value], $draft->version);
                } catch (UserFacingException $e) {
                    $problems[] = $e; // it is asked, and the user sees why
                }
            }
        }

        return new Read($draft, $problems);
    }
}
