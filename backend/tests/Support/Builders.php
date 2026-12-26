<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AccountKind;
use App\Domain\Finance\AccountService;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinanceCheck;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\TransferData;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reports\ReportService;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Models\User;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** An active user who works in Arabic. */
function user(): User
{
    return User::factory()->create();
}

/** Someone acting in the panel. */
function actor(?User $u = null): ActorContext
{
    return ActorContext::panel($u ?? user());
}

/** A database error as PDO reports it. For 23505/23503, put the constraint name in the message. */
function queryException(string $sqlState, string $message = 'test'): QueryException
{
    $pdo = new class($sqlState, $message) extends PDOException
    {
        public function __construct(string $sqlState, string $message)
        {
            parent::__construct($message);
            $this->code = $sqlState;
            $this->errorInfo = [$sqlState, 7, $message];
        }
    };

    return new QueryException('pgsql', 'select 1', [], $pdo);
}

/** An open season. Each given amount is set through its own service method; '0' is a zero fee. */
function season(int $year = 2027, ?string $priceEgp = null, ?string $feeEgp = null): Season
{
    $svc = app(SeasonService::class);
    $s = $svc->create(actor(), "موسم {$year}", $year);

    if ($priceEgp !== null) {
        $s = $svc->setSellingPrice(actor(), $s, Money::parsePositive($priceEgp), null, $s->version);
    }

    if ($feeEgp !== null) {
        $s = $svc->setSlaughterFee(actor(), $s, Money::parseNonNegative($feeEgp), null, $s->version);
    }

    return $s;
}

function customer(string $phone = '01112345678', string $name = 'أحمد محمد', ?string $secondPhone = null): Customer
{
    return app(CustomerService::class)->create(actor(), $name, array_values(array_filter([$phone, $secondPhone])));
}

function reservation(Season $s, Customer $c, string $share = '1/4', ?string $beneficiary = null): Reservation
{
    return app(ReservationService::class)->create(actor(), $s, $c, ShareFraction::parse($share), $beneficiary);
}

/** The farm with this name, created with its owner the first time. */
function farm(string $name = 'مزرعة الخير'): Farm
{
    $svc = app(FarmService::class);

    return Farm::firstWhere('name', $name) ?? $svc->createFarm(actor(), $svc->createOwner(actor(), "صاحب {$name}"), $name);
}

/** Agrees the farm's price for the season, or does nothing when it already has that value. */
function farmPrice(Season $s, Farm $f, string $egp, ?string $reason = null): FarmSeasonPrice
{
    $current = FarmSeasonPrice::forFarm($s->id, $f->id);

    return app(FarmService::class)->setSeasonPurchasePrice(actor(), $s, $f, Money::parsePositive($egp), $reason, $current->version);
}

/** Two calls with one farm name give two orders from the same farm. */
function farmOrder(Season $s, int $count = 10, ?string $priceEgp = null, string $farmName = 'مزرعة الخير'): FarmOrder
{
    $f = farm($farmName);

    if ($priceEgp !== null) {
        farmPrice($s, $f, $priceEgp);
    }

    return app(FarmService::class)->createOrder(actor(), $s, $f, $count);
}

function cow(FarmOrder $o, ?string $kg = null, ?string $tag = null): Cow
{
    return app(FarmService::class)->registerCow(actor(), $o, $tag, $kg === null ? null : WeightKg::parse($kg));
}

function group(Season $s): CowGroup
{
    return app(GroupAllocationService::class)->createGroup(actor(), $s);
}

/** @param array<int, Reservation> $reservations */
function addMembers(CowGroup $g, array $reservations): void
{
    foreach ($reservations as $r) {
        app(GroupAllocationService::class)->addMember(actor(), $g, $r);
    }
}

function assignCow(CowGroup $g, Cow $c): void
{
    app(GroupAllocationService::class)->assignCow(actor(), $g, $c);
}

function calc(): ChargeCalculator
{
    return app(ChargeCalculator::class);
}

function egp(string $amount): Money
{
    return Money::parseNonNegative($amount);
}

/** The cash account with this name, opened on 2026-01-01 the first time. */
function account(string $name = 'الخزنة', string $openingEgp = '0'): FinancialAccount
{
    return FinancialAccount::firstWhere('name', $name)
        ?? app(AccountService::class)->create(actor(), $name, AccountKind::Cash, egp($openingEgp), CarbonImmutable::parse('2026-01-01'));
}

/** Cash that moved today, unless another account or date is given. */
function move(string $egp, ?FinancialAccount $a = null, ?string $on = null): Movement
{
    return new Movement(egp($egp), $a ?? account(), PaymentMethod::Cash, $on === null ? BusinessDate::today() : CarbonImmutable::parse($on));
}

/**
 * @param  list<array{Reservation|FarmOrder|FarmInstallment, string}>  $to  pairs of target and amount
 * @return list<AllocationLine>
 */
function lines(array $to): array
{
    return array_map(fn (array $line) => new AllocationLine($line[0], egp($line[1])), $to);
}

/** @param list<array{Reservation, string}> $to */
function pay(Customer $payer, Season $s, string $egp, array $to = [], ?FinancialAccount $account = null, ?string $key = null): FinancialTransaction
{
    return app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $payer, move($egp, $account), lines($to)), $key ?? (string) Str::uuid(), true);
}

/** @param list<array{FarmOrder|FarmInstallment, string}> $to */
function payFarm(Farm $f, Season $s, string $egp, array $to = [], ?FinancialAccount $account = null): FinancialTransaction
{
    return app(PaymentService::class)->postFarmPayment(actor(), new FarmPaymentData($s, $f, move($egp, $account), lines($to)), (string) Str::uuid(), true);
}

function spend(Season $s, OutflowCategory $c, string $egp): FinancialTransaction
{
    return app(PaymentService::class)->postOtherOutflow(actor(), new OtherOutflowData($s, $c, move($egp), 'مصاريف'), (string) Str::uuid(), true);
}

function balances(): BalanceService
{
    return app(BalanceService::class);
}

/**
 * A group with these members and a cow: the given one, or a new one of 450 kg from مزرعة الخير.
 *
 * @param  array<int, Reservation>  $reservations
 */
function seat(Season $s, array $reservations, ?Cow $cow = null): CowGroup
{
    $g = group($s);
    addMembers($g, $reservations);
    assignCow($g, $cow ?? cow(farmOrder($s, 1), '450'));

    return $g;
}

/** A quarter of a cow of 450 kg at 200, with a fee of 5,000: 22,500 + 1,250 = 23,750. */
function finalReservation(Season $s, string $phone = '01112345678', string $name = 'أحمد محمد'): Reservation
{
    $r = reservation($s, customer($phone, $name));
    seat($s, [$r]);

    return $r;
}

function refund(Reservation $r, string $egp): FinancialTransaction
{
    return app(RefundService::class)->refund(actor(), RefundData::forReservation($r, move($egp), 'رد مبلغ'), (string) Str::uuid(), true);
}

/** A real one-pixel JPEG. Another note makes another file. */
function jpeg(string $note = ''): string
{
    return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=').$note;
}

/** The path of a new temporary file with this content, as an upload leaves it. */
function temporaryFile(string $contents): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'udh');
    file_put_contents($path, $contents);

    return $path;
}

function reports(): ReportService
{
    return app(ReportService::class);
}

function transfer(Season $s, string $egp, FinancialAccount $from, FinancialAccount $to): FinancialTransaction
{
    return app(PaymentService::class)->postTransfer(actor(), new TransferData($s, move($egp, $from), $to), (string) Str::uuid(), true);
}

function cancelReservation(Reservation $r, string $reason = 'اعتذر'): Reservation
{
    return app(ReservationService::class)->cancel(actor(), $r, $reason);
}

/**
 * The file a Livewire component just offered for download.
 *
 * @return array<string, list<Row>> rows by sheet name
 */
function exportedSheets(Testable $component): array
{
    expect($component->effects['download']['name'] ?? '')->toMatch('/^udhiyah-[a-z-]+-\d{4}-\d{2}-\d{2}\.xlsx$/');
    $reader = new XlsxReader;
    $reader->open(temporaryFile(base64_decode($component->effects['download']['content'])));
    $sheets = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        $sheets[$sheet->getName()] = iterator_to_array($sheet->getRowIterator(), false);
    }
    $reader->close();

    return $sheets;
}

/** @return list<list<mixed>> the values of the first sheet */
function exportedRows(Testable $component): array
{
    return array_map(fn (Row $row) => $row->toArray(), array_values(exportedSheets($component))[0]);
}

/** The figures of a season where everybody paid what they owed. The M2 and M3 exit tests end with the same ones. */
function expectSettled(Season $s): void
{
    $result = reports()->seasonResult($s->fresh());
    $customers = reports()->customerBalances($s->fresh())->summary;
    $farms = $result->farms;
    expect(array_map(fn (Money $m) => $m->piasters, [
        'customers remaining' => $customers->remaining(), 'customers overpaid' => $customers->overpaid(),
        'credit' => $customers->unallocatedCredit->plus($customers->creditOnCancelled()),
        'farms remaining' => $farms->remaining(), 'farms overpaid' => $farms->overpaid(), 'farms unallocated' => $farms->unallocated(),
        'margin' => $result->margin(), 'fees' => $result->feesCharged, 'butcher' => $result->butcherPaid,
        'difference' => $result->slaughteringDifference(), 'kept' => $result->keptAmounts, 'other' => $result->otherOutflows,
    ]))->toBe([
        'customers remaining' => 0, 'customers overpaid' => 0, 'credit' => 0,
        'farms remaining' => 0, 'farms overpaid' => 0, 'farms unallocated' => 0,
        'margin' => 225_000, 'fees' => 500_000, 'butcher' => 400_000, 'difference' => 100_000, 'kept' => 125_000, 'other' => 60_000,
    ])->and($customers->notFinalCount())->toBe(0)->and($result->reservationsNotFinal)->toBe(0);

    $net = reports()->cashFlow(new CashFlowFilter($s))->net();
    $accounts = balances()->accounts(FinancialAccount::pluck('id')->all());
    expect($net->piasters)->toBe(390_000)
        ->and(Money::sum($accounts)->piasters)->toBe(150_000 + $net->piasters)
        ->and(app(FinanceCheck::class)->problems())->toBe([]);
}
