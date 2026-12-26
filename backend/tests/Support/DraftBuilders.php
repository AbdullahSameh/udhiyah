<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\PostingService;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Receipt;
use App\Domain\Finance\ReceiptService;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupStatus;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\ActorContext;
use Illuminate\Support\Facades\Storage;

/** An operation that was started, with these answers. 'season' chooses its season. */
function draft(?DraftType $type, array $answers = [], ?ActorContext $actor = null, ?string $text = null): OperationDraft
{
    return app(DraftService::class)->open($actor ?? actor(), $type, $answers, sourceText: $text);
}

/** Saves an operation as it is on its latest card. */
function post(OperationDraft $draft, ?ActorContext $actor = null): OperationDraft
{
    return app(PostingService::class)->post($actor ?? actor(), $draft->id, $draft->version);
}

/** The answers every movement of money needs. */
function paid(int $piasters, array $more = []): array
{
    return ['amount' => $piasters, 'method' => 'cash', 'account' => account()->id, ...$more];
}

/**
 * One valid example of every operation.
 *
 * @return array<string, Closure(Season): array{answers: array<string, mixed>, check: Closure(): mixed, receipt?: bool}> by type
 */
function operationCases(): array
{
    $farms = fn (): FarmService => app(FarmService::class);
    $lastTx = fn (): FinancialTransaction => FinancialTransaction::query()->orderByDesc('id')->firstOrFail();
    $paidReservation = function (Season $s) {
        $r = reservation($s, customer());

        return [$r, pay($r->customer, $s, '1,000', [[$r, '1,000']])];
    };

    return [
        'customer_payment' => function (Season $s): array {
            $r = reservation($s, customer());

            return ['answers' => ['payer' => ['id' => $r->customer_id], ...paid(50_000)], 'check' => fn () => expect(balances()->reservationNetPaid($r)->piasters)->toBe(50_000)];
        },
        'reservation' => fn (Season $s): array => [
            'answers' => ['customer' => ['name' => 'علي', 'phones' => ['01112345678']], 'share' => '1/4', 'with_payment' => true, ...paid(50_000), 'beneficiary' => 'والده'],
            'check' => fn () => expect(Reservation::sole())->beneficiary_name->toBe('والده')->share_units->toBe(105)
                ->and(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(50_000),
        ],
        'farm_payment' => function (Season $s): array {
            $o = farmOrder($s);

            return ['answers' => ['farm' => $o->farm_id, ...paid(50_000), 'lines' => [['order' => $o->id, 'amount' => 30_000]]],
                'check' => fn () => expect(balances()->farmOrderPaid($o)->piasters)->toBe(30_000)->and(balances()->farmUnallocated($o->farm_id, $s->id)->piasters)->toBe(20_000)];
        },
        'other_outflow' => fn (Season $s): array => [
            'answers' => ['category' => 'slaughtering', ...paid(7_000), 'purpose' => 'جزار', 'payee' => 'حسن'],
            'check' => fn () => expect($lastTx())->type->value->toBe('other_outflow')->amount->piasters->toBe(7_000)->payee_text->toBe('حسن')->reason->toBe('جزار'),
        ],
        'transfer' => fn (Season $s): array => [
            'answers' => ['account' => account()->id, 'to_account' => account('البنك')->id, 'amount' => 7_000],
            'check' => fn () => expect(balances()->account(account('البنك'))->piasters)->toBe(7_000),
        ],
        'refund' => function (Season $s) use ($paidReservation): array {
            [$r] = $paidReservation($s);

            return ['answers' => ['reservation' => $r->id, ...paid(40_000), 'reason' => 'طلب العميل'], 'check' => fn () => expect(balances()->reservationNetPaid($r)->piasters)->toBe(60_000)];
        },
        'kept_amount' => function (Season $s) use ($paidReservation): array {
            [$r] = $paidReservation($s);
            cancelReservation($r);

            return ['answers' => ['reservation' => $r->id, 'amount' => 12_500, 'reason' => 'مصاريف'], 'check' => fn () => expect($r->fresh()->kept_amount->piasters)->toBe(12_500)];
        },
        'move_money' => function (Season $s) use ($paidReservation): array {
            [$r] = $paidReservation($s);
            $to = reservation($s, customer('01012345678'));

            return ['answers' => ['from' => ['reservation' => $r->id], 'to' => ['reservation' => $to->id], 'amount' => 30_000, 'reason' => 'نقل'],
                'check' => fn () => expect(balances()->reservationNetPaid($to)->piasters)->toBe(30_000)];
        },
        'allocate' => function (Season $s): array {
            $r = reservation($s, customer());
            $tx = pay($r->customer, $s, '1,000');

            return ['answers' => ['transaction' => $tx->id, 'target' => ['reservation' => $r->id]], 'check' => fn () => expect(balances()->reservationNetPaid($r)->piasters)->toBe(100_000)];
        },
        'void_allocation' => function (Season $s) use ($paidReservation): array {
            [$r, $tx] = $paidReservation($s);

            return ['answers' => ['allocation' => $tx->allocations()->sole()->id, 'reason' => 'خطأ'], 'check' => fn () => expect(balances()->reservationNetPaid($r)->isZero())->toBeTrue()];
        },
        'correction' => function (Season $s) use ($paidReservation): array {
            [$r, $tx] = $paidReservation($s);

            return ['answers' => ['transaction' => $tx->id, 'amount' => 90_000, 'reason' => 'خطأ'],
                'check' => fn () => expect($tx->fresh()->correctedBy)->amount->piasters->toBe(90_000)->and(balances()->reservationNetPaid($r)->piasters)->toBe(90_000)];
        },
        'reversal' => function (Season $s) use ($paidReservation): array {
            [$r, $tx] = $paidReservation($s);

            return ['answers' => ['transaction' => $tx->id, 'reason' => 'لم يحدث'], 'check' => fn () => expect($tx->fresh()->isReversed())->toBeTrue()];
        },
        'attach_receipt' => function (Season $s) use ($paidReservation): array {
            [, $tx] = $paidReservation($s);

            return ['answers' => ['transaction' => $tx->id], 'receipt' => true, 'check' => fn () => expect(Receipt::sole()->transaction_id)->toBe($tx->id)];
        },
        'reservation_share' => function (Season $s): array {
            $r = reservation($s, customer());

            return ['answers' => ['reservation' => $r->id, 'share' => '1/2', 'reason' => 'طلب'], 'check' => fn () => expect((string) $r->fresh()->share())->toBe('1/2')];
        },
        'reservation_details' => function (Season $s): array {
            $r = reservation($s, customer(), beneficiary: 'والده');

            return ['answers' => ['reservation' => $r->id, 'beneficiary' => 'والدته'], 'check' => fn () => expect($r->fresh()->beneficiary_name)->toBe('والدته')];
        },
        'reservation_cancel' => function (Season $s): array {
            $r = reservation($s, customer());

            return ['answers' => ['reservation' => $r->id, 'reason' => 'اعتذر'], 'check' => fn () => expect($r->fresh())->isActive()->toBeFalse()->cancel_reason->toBe('اعتذر')];
        },
        'customer_create' => fn (Season $s): array => [
            'answers' => ['name' => 'علي', 'phone' => '01112345678', 'second_phone' => '01012345678', 'notes' => 'جار'],
            'check' => fn () => expect(Customer::sole())->name->toBe('علي')->notes->toBe('جار')->and(Customer::sole()->phones->map->local()->all())->toBe(['01112345678', '01012345678']),
        ],
        'customer_rename' => fn (Season $s): array => [
            'answers' => ['customer' => ['id' => customer()->id], 'name' => 'أحمد علي', 'reason' => 'تصحيح'], 'check' => fn () => expect(Customer::sole()->name)->toBe('أحمد علي'),
        ],
        'customer_add_phone' => fn (Season $s): array => [
            'answers' => ['customer' => ['id' => customer()->id], 'phone' => '01012345678'], 'check' => fn () => expect(Customer::sole()->phones()->count())->toBe(2),
        ],
        'customer_primary_phone' => function (Season $s): array {
            $c = customer(secondPhone: '01012345678');

            return ['answers' => ['customer' => ['id' => $c->id], 'phone' => $c->phones()->where('is_primary', false)->sole()->id],
                'check' => fn () => expect($c->fresh()->primaryPhone->local())->toBe('01012345678')];
        },
        'customer_release_phone' => function (Season $s): array {
            $c = customer(secondPhone: '01012345678');

            return ['answers' => ['customer' => ['id' => $c->id], 'phone' => $c->primaryPhone->id, 'reason' => 'غيّر رقمه'],
                'check' => fn () => expect($c->fresh()->phones->map->local()->all())->toBe(['01012345678'])];
        },
        'customer_notes' => fn (Season $s): array => [
            'answers' => ['customer' => ['id' => customer()->id], 'notes' => 'يفضل الاتصال'], 'check' => fn () => expect(Customer::sole()->notes)->toBe('يفضل الاتصال'),
        ],
        'group_create' => function (Season $s): array {
            $r = reservation($s, customer());

            return ['answers' => ['reservation' => $r->id, 'notes' => 'الأولى'], 'check' => fn () => expect(CowGroup::sole())->notes->toBe('الأولى')->and($r->activeMembership()->exists())->toBeTrue()];
        },
        'group_add_member' => function (Season $s): array {
            [$g, $r] = [group($s), reservation($s, customer())];

            return ['answers' => ['group' => $g->id, 'reservation' => $r->id], 'check' => fn () => expect($g->activeMembers()->sole()->reservation_id)->toBe($r->id)];
        },
        'group_remove_member' => function (Season $s): array {
            addMembers($g = group($s), [reservation($s, customer())]);

            return ['answers' => ['group' => $g->id, 'member' => $g->activeMembers()->sole()->id, 'reason' => 'خرج'], 'check' => fn () => expect($g->activeMembers()->count())->toBe(0)];
        },
        'group_move_member' => function (Season $s): array {
            addMembers($g = group($s), [reservation($s, customer())]);
            $to = group($s);

            return ['answers' => ['group' => $g->id, 'member' => $g->activeMembers()->sole()->id, 'other_group' => $to->id, 'reason' => 'نقل'],
                'check' => fn () => expect([$g->activeMembers()->count(), $to->activeMembers()->count()])->toBe([0, 1])];
        },
        'group_replace_member' => function (Season $s): array {
            addMembers($g = group($s), [reservation($s, customer())]);
            $new = reservation($s, customer('01012345678'));

            return ['answers' => ['group' => $g->id, 'member' => $g->activeMembers()->sole()->id, 'reservation' => $new->id, 'reason' => 'تبديل'],
                'check' => fn () => expect($g->activeMembers()->sole()->reservation_id)->toBe($new->id)];
        },
        'group_assign_cow' => function (Season $s): array {
            [$g, $c] = [group($s), cow(farmOrder($s))];

            return ['answers' => ['group' => $g->id, 'cow' => $c->id], 'check' => fn () => expect($g->fresh()->activeCow->id)->toBe($c->id)];
        },
        'group_unassign_cow' => function (Season $s): array {
            assignCow($g = group($s), cow(farmOrder($s)));

            return ['answers' => ['group' => $g->id, 'reason' => 'مرضت'], 'check' => fn () => expect($g->fresh()->activeCow)->toBeNull()];
        },
        'group_close' => function (Season $s): array {
            $g = group($s);

            return ['answers' => ['group' => $g->id, 'reason' => 'اكتملت'], 'check' => fn () => expect($g->fresh()->status)->toBe(GroupStatus::Closed)];
        },
        'group_reopen' => function (Season $s): array {
            $g = app(GroupAllocationService::class)->closeGroup(actor(), group($s), 'x');

            return ['answers' => ['group' => $g->id, 'reason' => 'تعديل'], 'check' => fn () => expect($g->fresh()->isOpen())->toBeTrue()];
        },
        'farm_create' => fn (Season $s): array => [
            'answers' => ['name' => 'مزرعة النور', 'owner' => ['name' => 'سعيد'], 'owner_phone' => '01112345678', 'location' => 'الفيوم'],
            'check' => fn () => expect(Farm::sole())->name->toBe('مزرعة النور')->location->toBe('الفيوم')->and(Farm::sole()->owner)->name->toBe('سعيد')->phone->toBe('01112345678'),
        ],
        'farm_order' => fn (Season $s): array => [
            'answers' => ['farm' => farm()->id, 'count' => 12, 'notes' => 'عجول'], 'check' => fn () => expect(FarmOrder::sole())->agreed_count->toBe(12)->notes->toBe('عجول'),
        ],
        'farm_order_count' => function (Season $s): array {
            $o = farmOrder($s, 10);

            return ['answers' => ['order' => $o->id, 'count' => 0, 'reason' => 'ألغي'], 'check' => fn () => expect($o->fresh()->agreed_count)->toBe(0)];
        },
        'installment_add' => fn (Season $s): array => [
            'answers' => ['order' => farmOrder($s)->id, 'due_on' => '2027-05-01', 'amount' => 100_000],
            'check' => fn () => expect(FarmInstallment::sole())->due_on->toDateString()->toBe('2027-05-01')->planned_amount->piasters->toBe(100_000),
        ],
        'installment_edit' => function (Season $s) use ($farms): array {
            $i = $farms()->addInstallment(actor(), farmOrder($s), plannedAmount: egp('500'), notes: 'أول');

            return ['answers' => ['installment' => $i->id, 'amount' => 60_000], 'check' => fn () => expect($i->fresh())->planned_amount->piasters->toBe(60_000)->notes->toBe('أول')];
        },
        'installment_remove' => fn (Season $s): array => [
            'answers' => ['installment' => $farms()->addInstallment(actor(), farmOrder($s))->id], 'check' => fn () => expect(FarmInstallment::count())->toBe(0),
        ],
        'cow_register' => function (Season $s): array {
            $o = farmOrder($s);

            return ['answers' => ['order' => $o->id, 'tag' => 'A-7', 'weight' => '450.5'], 'check' => fn () => expect($o->cows()->sole())->tag->toBe('A-7')->weight_kg->centiKg->toBe(45_050)];
        },
        'cow_tag' => function (Season $s): array {
            $c = cow(farmOrder($s));

            return ['answers' => ['cow' => $c->id, 'tag' => 'B-1'], 'check' => fn () => expect($c->fresh()->tag)->toBe('B-1')];
        },
        'cow_weight' => function (Season $s): array {
            $c = cow(farmOrder($s));

            return ['answers' => ['cow' => $c->id, 'weight' => 45_000], 'check' => fn () => expect($c->fresh()->weight_kg->centiKg)->toBe(45_000)];
        },
        'cow_remove' => function (Season $s): array {
            $c = cow(farmOrder($s));

            return ['answers' => ['cow' => $c->id, 'reason' => 'نفقت'], 'check' => fn () => expect($c->fresh()->isRemoved())->toBeTrue()];
        },
        'selling_price' => fn (Season $s): array => ['answers' => ['price' => 20_000], 'check' => fn () => expect($s->fresh()->selling_price_per_kg->piasters)->toBe(20_000)],
        'slaughter_fee' => fn (Season $s): array => ['answers' => ['fee' => 0], 'check' => fn () => expect($s->fresh()->slaughter_fee_per_cow?->piasters)->toBe(0)],
        'farm_price' => fn (Season $s): array => [
            'answers' => ['farm' => farm()->id, 'price' => 19_700], 'check' => fn () => expect(FarmSeasonPrice::forFarm($s->id, farm()->id)->purchase_price_per_kg->piasters)->toBe(19_700),
        ],
    ];
}

/** The example of a type as a draft that is ready to be saved, and what to check afterwards. */
function readyDraft(DraftType $type, ?Season $s = null): array
{
    Storage::fake('receipts');
    $s ??= Season::query()->where('is_current', true)->first() ?? season();
    $case = operationCases()[$type->value]($s);
    $draft = draft($type, $case['answers']);
    if ($case['receipt'] ?? false) {
        $draft = app(DraftService::class)->addReceipt(actor(), $draft, app(ReceiptService::class)->store(actor(), temporaryFile(jpeg())));
    }

    return [$draft, $case['check']];
}
