<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Reservations\Reservation;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Support\Money;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;

/**
 * Splits an amount over several reservations or orders: choose one, say how much, choose the next one.
 * Until it is finished it is only in the session: {lines: [{reservation|order|installment, amount}], target: "r12" or null}.
 */
final readonly class SplitEditor
{
    public const string START = 's';

    /** All that is left goes to the chosen one. */
    public const string REST = 'r';

    /** What is left goes nowhere. */
    public const string DONE = 'd';

    public const string CHOOSE = 't:';

    public const array NEW = ['lines' => [], 'target' => null];

    public function __construct(private Wizard $wizard, private BalanceService $balances) {}

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    public function message(OperationDraft $draft, DraftField $field, array $state, int $page, ?string $search): Message
    {
        $isFarm = $field->option('farm') !== null;
        $left = self::left($draft, $state);
        $lines = $this->given($state)->lines('lines') ?? [];
        $text = [
            DraftText::type($draft->type),
            '',
            __('Split :amount', ['amount' => Show::money($draft->given()->money('amount'))]),
            ...array_map(fn (array $line) => '• '.DraftText::choice($line['target']).': '.Show::money($line['amount']), $lines),
            __('Left: :amount', ['amount' => Show::money($left)]),
            '',
        ];
        $button = fn (string $label, string $argument) => Button::draft($label, DraftAction::Split, $draft, $argument);
        $cancel = Button::draft(__('Cancel'), DraftAction::Cancel, $draft);

        if ($state['target'] !== null) {
            $target = (new Answers(['target' => AnswerReader::targetOf($state['target'])]))->target('target');

            $rest = $this->rest($draft, $state['target'], $left);

            return new Message(implode("\n", [...$text, __('How much for this one? :target', ['target' => DraftText::choice($target)])]),
                Rows::of([$rest->isZero() ? null : $button(($rest->equals($left) ? __('All that is left: :amount', ['amount' => Show::money($rest)]) : __('What remains on it: :amount', ['amount' => Show::money($rest)])), self::REST), $cancel], 1));
        }

        $taken = array_map(fn (array $line) => AnswerReader::targetCode($line['target']), $lines);

        return new Message(implode("\n", [...$text, $lines === [] ? __('Choose the first one.') : __('Choose the next one.'),
            ...($isFarm ? [] : [__('For someone else, write their name, mobile number or the reference of the reservation.')])]), [
                ...$this->wizard->choiceRows($draft, $field, $page, $search, function (mixed $choice) use ($button): Button {
                    /** @var Reservation|FarmOrder|FarmInstallment $choice */
                    return $button(DraftText::choice($choice), self::CHOOSE.AnswerReader::targetCode($choice));
                }, $taken),
                ...($lines === [] ? [] : [[$button($isFarm ? __('The rest is on no order') : __('The rest stays as credit'), self::DONE)]]),
                [$cancel],
            ]);
    }

    /**
     * @param  array{lines: list<array<string, int>>, target: string|null}  $state
     * @param  Money|null  $amount  null: all that is left
     * @return array{lines: list<array<string, int>>, target: string|null}
     */
    public function add(OperationDraft $draft, array $state, ?Money $amount): array
    {
        $left = self::left($draft, $state);
        if ($state['target'] === null) {
            throw new InvalidAnswer;
        }
        $amount ??= $this->rest($draft, $state['target'], $left);
        if ($amount->isZero() || $amount->exceeds($left)) {
            throw new AllocationExceedsPayment;
        }

        return ['lines' => [...$state['lines'], [...AnswerReader::targetOf($state['target']), 'amount' => $amount->piasters]], 'target' => null];
    }

    /** What a line gets without a typed amount: never more than what remains on its record (A-36). A correction replaces what is there. */
    private function rest(OperationDraft $draft, string $code, Money $left): Money
    {
        $target = (new Answers(['target' => AnswerReader::targetOf($code)]))->target('target');
        $remaining = match (true) {
            $draft->type === DraftType::Correction, $target === null => null,
            $target instanceof Reservation => $this->balances->reservation($target)->remaining(),
            default => $this->balances->farmOrder($target instanceof FarmInstallment ? $target->order : $target)->remaining(),
        };

        return $remaining !== null && $left->exceeds($remaining) ? $remaining : $left;
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    public static function left(OperationDraft $draft, array $state): Money
    {
        return ($draft->given()->money('amount') ?? Money::zero())->minus(Money::sum(array_map(fn (array $line) => Money::fromPiasters($line['amount']), $state['lines'])));
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    private function given(array $state): Answers
    {
        return new Answers(['lines' => $state['lines']]);
    }
}
