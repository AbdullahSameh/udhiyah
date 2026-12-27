<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\OperationDraft;

/** The operation in front of someone, and what they were asked about it. */
final readonly class Asked
{
    /** The text a list was searched with, for its other pages and for "new customer". */
    public const string SEARCH = 'search';

    /** The version of the operation that the question was about. */
    public const string VERSION = 'version';

    /** An amount that is being split: see SplitEditor. */
    public const string SPLIT = 'split';

    /**
     * @param  string|null  $awaiting  name of the field a typed answer is for
     * @param  array<string, mixed>  $data  by the constants above
     */
    public function __construct(private ?OperationDraft $draft, public ?string $awaiting, public array $data) {}

    /** While it can still be changed. */
    public function openDraft(): ?OperationDraft
    {
        return $this->draft?->isOpen() === true ? $this->draft : null;
    }

    public function isAbout(OperationDraft $draft): bool
    {
        return $this->draft?->id === $draft->id;
    }
}
