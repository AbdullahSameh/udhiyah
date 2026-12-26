<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Intake;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\UserFacingException;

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
