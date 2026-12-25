<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AccountService;
use App\Domain\Finance\AllocationStatus;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReceiptService;
use App\Domain\Finance\TransactionType;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\BusinessDate;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Filament\Resources\Transactions\RelationManagers\AllocationsRelationManager;
use App\Filament\Resources\Transactions\RelationManagers\ReceiptsRelationManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake('receipts');
    $this->actingAs(user());
});

/** @return array<string, mixed> what someone types for a payment, with the changes given */
function typed(array $changes = []): array
{
    return ['amount' => '5,000', 'account_id' => account()->id, 'method' => 'cash', ...$changes];
}

function upload(string $contents, string $name = 'r.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

function viewTx(FinancialTransaction $tx): Testable
{
    return livewire(ViewTransaction::class, ['record' => $tx->id]);
}

function under(string $manager, FinancialTransaction $tx): Testable
{
    return livewire($manager, ['ownerRecord' => $tx, 'pageClass' => ViewTransaction::class]);
}

it('records a payment for two reservations with a receipt', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];

    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: typed([
        'customer_id' => $a->customer_id, 'amount' => '٣٠٬٠٠٠', 'method' => 'instapay', 'external_ref' => 'REF-1', 'paid_by_note' => 'أخوه',
        'allocations' => [['reservation_id' => $a->id, 'amount' => '20,000'], ['reservation_id' => $b->id, 'amount' => '10,000']],
        'receipt' => upload(jpeg()),
    ]))->assertHasNoActionErrors();

    expect(FinancialTransaction::sole())
        ->amount->piasters->toBe(3_000_000)->method->toBe(PaymentMethod::InstaPay)->external_ref->toBe('REF-1')->paid_by_note->toBe('أخوه')
        ->season_id->toBe($s->id)->occurred_on->toEqual(BusinessDate::today())
        ->receipts->toHaveCount(1)->activeAllocations->toHaveCount(2)
        ->and(balances()->reservationNetPaid($b)->piasters)->toBe(1_000_000);
});

it('keeps a payment without a reservation as credit', function () {
    $s = season();
    $c = customer();
    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: typed(['customer_id' => $c->id]))->assertHasNoActionErrors();

    expect(balances()->customerCredit($c->id, $s->id)->piasters)->toBe(500_000);
});

it('asks for a tick before saving a possible duplicate', function () {
    $s = season();
    $first = pay(customer(), $s, '5,000');

    $page = livewire(ListTransactions::class)->mountAction('recordCustomerPayment')->assertSchemaComponentHidden('accept_duplicate')
        ->fillForm(typed(['customer_id' => $first->customer_id]))->callMountedAction()
        ->assertHasActionErrors(['accept_duplicate'])->assertSchemaComponentVisible('accept_duplicate');
    expect($page->errors()->first('mountedActions.0.data.accept_duplicate'))->toContain($first->reference);
    $page->fillForm(['accept_duplicate' => true])->callMountedAction()->assertHasNoActionErrors();

    expect(FinancialTransaction::count())->toBe(2);
});

it('saves nothing until a receipt that was used before is accepted', function () {
    $s = season();
    $first = pay(customer(), $s, '5,000');
    app(ReceiptService::class)->attach(actor(), $first, temporaryFile(jpeg()));

    $page = livewire(ListTransactions::class)->mountAction('recordCustomerPayment')
        ->fillForm(typed(['customer_id' => $first->customer_id, 'amount' => '6,000', 'receipt' => upload(jpeg())]))
        ->callMountedAction()->assertHasActionErrors(['accept_same_receipt']);
    expect(FinancialTransaction::count())->toBe(1)->and($page->errors()->first('mountedActions.0.data.accept_same_receipt'))->toContain($first->reference);

    $page->fillForm(['accept_same_receipt' => true])->callMountedAction()->assertHasNoActionErrors();
    expect(FinancialTransaction::latest('id')->first()->receipts)->toHaveCount(1);
});

it('asks about the duplicate and about the receipt apart (AC-61)', function () {
    $s = season();
    $first = pay(customer(), $s, '5,000');
    app(ReceiptService::class)->attach(actor(), $first, temporaryFile(jpeg()));
    $record = fn (array $data) => livewire(ListTransactions::class)->mountAction('recordCustomerPayment')
        ->fillForm(typed(['customer_id' => $first->customer_id, 'receipt' => upload(jpeg()), ...$data]))->callMountedAction();

    // One tick never answers the other question, and nothing is saved until both are answered.
    $record(['accept_duplicate' => true])->assertHasActionErrors(['accept_same_receipt'])->assertHasNoActionErrors(['accept_duplicate']);
    $record(['accept_same_receipt' => true])->assertHasActionErrors(['accept_duplicate'])->assertHasNoActionErrors(['accept_same_receipt']);
    expect(FinancialTransaction::count())->toBe(1);

    $record(['accept_duplicate' => true, 'accept_same_receipt' => true])->assertHasNoActionErrors();
    expect(FinancialTransaction::count())->toBe(2);
});

it('refuses a file that is no receipt and saves no payment', function () {
    season();
    livewire(ListTransactions::class)
        ->callAction('recordCustomerPayment', data: typed(['customer_id' => customer()->id, 'receipt' => upload('<html></html>')]))
        ->assertHasActionErrors(['receipt']);

    expect(FinancialTransaction::count())->toBe(0);
});

it('saves once when the same window is submitted twice', function () {
    season();
    $data = typed(['customer_id' => customer()->id, 'operation_key' => 'same-window']);

    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: $data)->assertHasNoActionErrors();
    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: $data)->assertHasNoActionErrors();
    expect(FinancialTransaction::count())->toBe(1);

    $keys = array_map(fn () => livewire(ListTransactions::class)->mountAction('recordCustomerPayment')->instance()->mountedActions[0]['data']['operation_key'], [1, 2]);
    expect($keys[0])->not->toBeEmpty()->not->toBe($keys[1]);
});

it('shows a wrong amount, account, date or allocation on its field', function () {
    $s = season();
    $r = reservation($s, customer());
    $closed = account('حساب قديم');
    app(AccountService::class)->setActive(actor(), $closed, false, $closed->version);

    livewire(ListTransactions::class)->mountAction('recordCustomerPayment')
        ->fillForm(typed(['customer_id' => null, 'amount' => 'abc', 'account_id' => $closed->id, 'method' => null]))
        ->callMountedAction()->assertHasActionErrors(['customer_id', 'amount', 'account_id', 'method'])
        ->fillForm(typed(['customer_id' => $r->customer_id, 'amount' => '0']))->callMountedAction()->assertHasActionErrors(['amount'])
        ->fillForm(['amount' => '100', 'occurred_on' => '2025-12-31'])->callMountedAction()->assertHasActionErrors(['occurred_on'])
        ->fillForm(['occurred_on' => BusinessDate::today()->addDay()->toDateString()])->callMountedAction()->assertHasActionErrors(['occurred_on'])
        ->fillForm(['occurred_on' => BusinessDate::today()->toDateString(), 'allocations' => [['reservation_id' => $r->id, 'amount' => '200']]])
        ->callMountedAction()->assertHasActionErrors(['allocations'])
        ->fillForm(['allocations' => [['reservation_id' => null, 'amount' => '50']]])->callMountedAction()->assertHasActionErrors(['allocations.0.reservation_id'])
        ->fillForm(['allocations' => [['reservation_id' => $r->id, 'amount' => 'x']]])->callMountedAction()->assertHasActionErrors(['allocations.0.amount']);

    expect(FinancialTransaction::count())->toBe(0);
});

it('pays a farm for an order and an installment', function () {
    $s = season();
    $o = farmOrder($s);
    $i = app(FarmService::class)->addInstallment(actor(), $o, null, egp('3,000'));

    livewire(ListTransactions::class)->callAction('payFarm', data: typed([
        'farm_id' => $o->farm_id,
        'allocations' => [['target' => "order:{$o->id}", 'amount' => '1,000'], ['target' => "installment:{$i->id}", 'amount' => '3,000']],
    ]))->assertHasNoActionErrors();

    expect(balances()->farmOrderPaid($o)->piasters)->toBe(400_000)->and(balances()->installmentPaid($i)->piasters)->toBe(300_000)
        ->and(balances()->farmUnallocated($o->farm_id, $s->id)->piasters)->toBe(100_000);
});

it('refuses an order of another farm on its field', function () {
    $s = season();
    [$o, $other] = [farmOrder($s), farmOrder($s, farmName: 'مزرعة البركة')];

    livewire(ListTransactions::class)
        ->callAction('payFarm', data: typed(['farm_id' => $o->farm_id, 'allocations' => [['target' => "order:{$other->id}", 'amount' => '1,000']]]))
        ->assertHasActionErrors(['allocations.0.target']);
});

it('records an expense and a transfer', function () {
    season();
    $bank = account('البنك');
    $page = fn () => livewire(ListTransactions::class);

    $page()->callAction('recordExpense', data: typed(['category' => 'slaughtering', 'payee' => 'الجزار', 'purpose' => 'ذبح 3 أبقار']))->assertHasNoActionErrors();
    $page()->callAction('recordExpense', data: typed(['category' => null, 'purpose' => '']))->assertHasActionErrors(['category', 'purpose']);
    $page()->callAction('transfer', data: ['amount' => '700', 'account_id' => account()->id, 'to_account_id' => account()->id])->assertHasActionErrors(['to_account_id'])
        ->fillForm(['to_account_id' => $bank->id])->callMountedAction()->assertHasNoActionErrors();

    expect(FinancialTransaction::where('type', TransactionType::OtherOutflow)->sole())->outflow_category->toBe(OutflowCategory::Slaughtering)->payee_text->toBe('الجزار')->reason->toBe('ذبح 3 أبقار')
        ->and(balances()->account($bank)->piasters)->toBe(70_000);
});

it('corrects a payment from a form filled with its values', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000', [[$r, '5,000']]);

    viewTx($tx)->mountAction('correct')
        ->assertActionDataSet(['customer_id' => $r->customer_id, 'amount' => '5,000', 'account_id' => $tx->account_id, 'method' => 'cash', 'occurred_on' => $tx->occurred_on->toDateString()])
        ->fillForm(['amount' => '3,000', 'reason' => ''])->callMountedAction()->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'رقم غلط', 'allocations' => [['reservation_id' => $r->id, 'amount' => '5,000']]])->callMountedAction()->assertHasActionErrors(['allocations'])
        ->fillForm(['allocations' => [['reservation_id' => $r->id, 'amount' => '3,000']]])->callMountedAction()->assertHasNoActionErrors();

    expect($tx->fresh()->isReversed())->toBeTrue()->and($tx->correctedBy()->sole())->amount->piasters->toBe(300_000)
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(300_000);
});

it('corrects only the amount of a payment that is all on one record', function (Closure $post, string $amount) {
    $tx = $post(season());
    $lines = viewTx($tx)->mountAction('correct')->get('mountedActions.0.data.allocations');
    expect(array_column($lines, 'amount'))->toBe([null]); // "all the rest", so it follows the new amount

    viewTx($tx)->mountAction('correct')->set('mountedActions.0.data.amount', $amount)->set('mountedActions.0.data.reason', 'رقم غلط')
        ->callMountedAction()->assertHasNoActionErrors();

    $new = $tx->correctedBy()->sole();
    expect($new->amount->format())->toBe($amount)->and($new->activeAllocations()->sole()->amount->format())->toBe($amount);
})->with([
    'customer payment' => [function ($s) {
        $r = reservation($s, customer());

        return pay($r->customer, $s, '7,000', [[$r, '7,000']]);
    }],
    'farm payment' => [function ($s) {
        $o = farmOrder($s);

        return payFarm($o->farm, $s, '7,000', [[$o, '7,000']]);
    }],
])->with(['less' => '6,500', 'more' => '8,000']);

it('corrects every kind of transaction', function (Closure $post, array $expected) {
    $s = season();
    $tx = $post($s);
    viewTx($tx)->mountAction('correct')->assertActionDataSet($expected)->fillForm(['amount' => '90', 'reason' => 'رقم غلط'])->callMountedAction()->assertHasNoActionErrors();

    expect($tx->correctedBy()->sole())->type->toBe($tx->type)->amount->piasters->toBe(9_000)->farm_id->toBe($tx->farm_id)->outflow_category->toBe($tx->outflow_category);
})->with([
    'farm payment' => [fn ($s) => payFarm(farm(), $s, '100'), ['amount' => '100']],
    'expense' => [fn ($s) => spend($s, OutflowCategory::Slaughtering, '100'), ['category' => 'slaughtering', 'purpose' => 'مصاريف']],
    'transfer' => [fn ($s) => transfer($s, '100', account(), account('البنك')), ['amount' => '100']],
    'refund' => [function ($s) {
        $r = reservation($s, customer());
        pay($r->customer, $s, '500', [[$r, '500']]);

        return refund($r, '100');
    }, ['purpose' => 'رد مبلغ']],
]);

it('reverses with a reason and marks both transactions', function () {
    $s = season();
    $tx = pay(customer(), $s, '5,000');

    viewTx($tx)->callAction('reverse', data: ['reason' => ''])->assertHasActionErrors(['reason'])
        ->fillForm(['reason' => 'مكرر'])->callMountedAction()->assertHasNoActionErrors();

    $reversal = $tx->reversedBy()->sole();
    livewire(ListTransactions::class)->assertSee(["عُكست بالمعاملة {$reversal->reference}", "تعكس المعاملة {$tx->reference}"]);
    viewTx($tx)->assertSee($reversal->reference);
    viewTx($reversal)->assertSee($tx->reference)->assertSee('مكرر');
});

it('says why money that was refunded can not be reversed', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000', [[$r, '5,000']]);
    refund($r, '1,000');

    viewTx($tx)->callAction('reverse', data: ['reason' => 'مكرر'])->assertNotified(__('domain.money_already_used'));
    expect($tx->fresh()->isReversed())->toBeFalse();
});

it('voids an allocation and shows the money as unallocated', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000', [[$r, '4,000']]);
    viewTx($tx)->assertSee('1,000 ج.م');

    under(AllocationsRelationManager::class, $tx)->assertSee($r->reference)
        ->callAction(TestAction::make('voidAllocation')->table($tx->allocations()->sole()), data: ['reason' => 'حجز غلط'])->assertHasNoActionErrors()
        ->assertSee('حجز غلط')->assertActionHidden(TestAction::make('voidAllocation')->table($tx->allocations()->sole()));

    expect($tx->allocations()->sole()->status)->toBe(AllocationStatus::Voided)->and(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(500_000);
});

it('puts unallocated money on a reservation or an order', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000');
    viewTx($tx)->mountAction('allocate')->assertActionDataSet(['amount' => '5,000'])
        ->fillForm(['reservation_id' => $r->id, 'amount' => '6,000'])->callMountedAction()->assertHasActionErrors(['amount'])
        ->fillForm(['amount' => '4,000'])->callMountedAction()->assertHasNoActionErrors();
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(400_000);

    $o = farmOrder($s);
    viewTx(payFarm($o->farm, $s, '700'))->callAction('allocate', data: ['target' => "order:{$o->id}", 'amount' => '700'])->assertHasNoActionErrors()->assertActionHidden('allocate');
    expect(balances()->farmOrderPaid($o)->piasters)->toBe(70_000);
});

it('attaches a receipt to a saved transaction and shows it', function () {
    $s = season();
    $tx = pay(customer(), $s, '5,000');
    viewTx($tx)->callAction('attachReceipt', data: ['receipt' => upload(jpeg())])->assertHasNoActionErrors();

    under(ReceiptsRelationManager::class, $tx)->assertCountTableRecords(1)
        ->mountAction(TestAction::make('open')->table($tx->receipts()->sole()))->assertMountedActionModalSeeHtml('/receipts/'.$tx->receipts()->sole()->attachment_id.'?expires=');
});

it('hides actions the domain would refuse', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000', [[$r, '3,000']]);
    $refund = refund($r, '1,000');
    $wrong = pay($r->customer, $s, '70', [[$r, '70']]);
    $reversal = app(CorrectionService::class)->reverse(actor(), $wrong, 'غلط', 'k');
    $void = fn (FinancialTransaction $of) => TestAction::make('voidAllocation')->table($of->allocations()->first());

    viewTx($tx)->assertActionVisible('allocate')->assertActionVisible('correct')->assertActionVisible('reverse')->assertActionVisible('attachReceipt');
    under(AllocationsRelationManager::class, $tx)->assertActionVisible($void($tx));
    viewTx($refund)->assertActionHidden('allocate')->assertActionVisible('correct')->assertActionVisible('reverse');
    under(AllocationsRelationManager::class, $refund)->assertActionHidden($void($refund));
    foreach ([$wrong, $reversal] as $done) {
        viewTx($done)->assertActionHidden('allocate')->assertActionHidden('correct')->assertActionHidden('reverse');
        under(AllocationsRelationManager::class, $done)->assertActionHidden($void($done));
    }

    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    viewTx($tx)->assertActionHidden('allocate')->assertActionHidden('correct')->assertActionHidden('reverse')->assertActionHidden('attachReceipt');
    under(AllocationsRelationManager::class, $tx)->assertActionHidden($void($tx));
    livewire(ListTransactions::class)->assertActionHidden('recordCustomerPayment')->assertActionHidden('payFarm')->assertActionHidden('recordExpense')->assertActionHidden('transfer');
});

it('filters and finds transactions, and exports what is left', function () {
    $old = season(2026);
    $s = season(2027);
    app(SeasonService::class)->setCurrent(actor(), $s);
    $bank = account('البنك');
    $other = pay(customer(), $old, '1');
    $a = pay(customer('01012345678', 'محمود علي'), $s, '2', account: $bank);
    $b = payFarm(farm(), $s, '3');
    $c = transfer($s, '4', account(), $bank);
    $list = fn () => livewire(ListTransactions::class);

    $list()->assertCanSeeTableRecords([$a, $b, $c])->assertCanNotSeeTableRecords([$other])
        ->filterTable('account_id', $bank->id)->assertCanSeeTableRecords([$a, $c])->assertCanNotSeeTableRecords([$b])
        ->filterTable('type', 'transfer')->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$a]);
    $list()->filterTable('occurred_on', ['to' => '2026-01-01'])->assertCanNotSeeTableRecords([$a, $b, $c]);
    $list()->filterTable('method', 'cash')->assertCanSeeTableRecords([$a, $b]);
    foreach ([[$a, 'محمود'], [$a, '01012345678'], [$b, 'الخير'], [$c, $c->reference]] as [$found, $term]) {
        $list()->searchTable($term)->assertCanSeeTableRecords([$found])->assertCountTableRecords(1);
    }

    $rows = exportedRows($list()->filterTable('type', 'farm_payment')->callAction('export'));
    expect($rows)->toHaveCount(2)->and($rows[1])->toContain($b->reference)->toContain('مزرعة الخير')->and($rows[1][array_search('المبلغ', $rows[0], true)])->toEqual(3);
});

it('keeps an audit entry for what was done in the panel', function () {
    season();
    livewire(ListTransactions::class)->callAction('recordCustomerPayment', data: typed(['customer_id' => customer()->id]));

    expect(AuditLog::where('action', 'payment.posted')->sole()->actor_user_id)->toBe(auth()->id());
});
