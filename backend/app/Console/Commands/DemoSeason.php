<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AccountKind;
use App\Domain\Finance\AccountService;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\Movement;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\TransferData;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Transactions;
use App\Models\User;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Everything goes through the services, as if someone typed it. The names and numbers are invented, so it can be shown to
 * anyone. Another demo season on the same day repeats the same payments, so each one is confirmed as a different payment.
 */
#[Signature('app:demo-season {--year=2030}')]
#[Description('Fill a new season with invented data. Not possible in production.')]
class DemoSeason extends Command
{
    private ActorContext $actor;

    private Season $season;

    public function handle(): int
    {
        $year = (int) $this->option('year');
        $user = User::query()->where('is_active', true)->orderBy('id')->first();
        $refusal = match (true) {
            app()->isProduction() => 'Demo data is not possible in production.',
            $year < 2000 || $year > 2100 => 'Choose a year from 2000 to 2100.',
            Season::query()->where('year', $year)->exists() => "There is already a season for {$year}. Choose another year with --year.",
            $user === null => 'Create a user first with app:create-user.',
            default => null,
        };
        if ($refusal !== null || $user === null) {
            $this->error((string) $refusal);

            return self::FAILURE;
        }

        $this->actor = ActorContext::panel($user);
        Transactions::run(fn () => $this->fill($year));
        $this->info("The demo season {$year} is ready.");

        return self::SUCCESS;
    }

    private function fill(int $year): void
    {
        $seasons = app(SeasonService::class);
        $this->season = $seasons->create($this->actor, "موسم تجريبي {$year}", $year);
        $this->season = $seasons->setSellingPrice($this->actor, $this->season, Money::parsePositive('200'), null, $this->season->version);
        $this->season = $seasons->setSlaughterFee($this->actor, $this->season, Money::parseNonNegative('5000'), null, $this->season->version);

        [$first, $second, $third] = [$this->order('مزرعة الوادي', 2, '197'), $this->order('مزرعة النخيل', 1, '195'), $this->order('مزرعة الريف', 3, '198')];
        $cows = [$this->cow($first, 'A-1', '450'), $this->cow($first, 'A-2', '420'), $this->cow($second, 'B-1', '400')];

        $people = array_map($this->customer(...), range(1, 5));
        $booked = [
            $this->reservation($people[0], '1/2'), $this->reservation($people[1], '1/4'), $this->reservation($people[2], '1/4'),
            $this->reservation($people[3], '1/4'), $this->reservation($people[0], '1/7', 'والد عميل تجريبي 1'),
            $this->reservation($people[4], '1/2'),
        ];
        $this->group(array_slice($booked, 0, 3), $cows[0]); // full
        $this->group(array_slice($booked, 3, 2), $cows[1]); // has room
        $this->group([$booked[5]], null);                   // waits for a cow

        [$box, $bank] = [$this->account('خزنة تجريبية', AccountKind::Cash), $this->account('بنك تجريبي', AccountKind::Bank)];
        $this->customerMoney($people, $booked, $box, $bank);
        $this->farmMoney([$first, $second, $third], $box, $bank);
    }

    /**
     * One paid in full, one paid for two people and was corrected, one owes, one waits, one cancelled.
     *
     * @param  list<Customer>  $people
     * @param  list<Reservation>  $booked
     */
    private function customerMoney(array $people, array $booked, FinancialAccount $box, FinancialAccount $bank): void
    {
        $pay = fn (Customer $payer, Movement $movement, AllocationLine ...$lines) => app(PaymentService::class)
            ->postCustomerPayment($this->actor, new CustomerPaymentData($this->season, $payer, $movement, array_values($lines)), $this->key(), acceptDuplicate: true);

        $wrong = $pay($people[0], $this->money('30000', $box), $this->on($booked[0], '20000'), $this->on($booked[1], '10000'));
        app(CorrectionService::class)->correct($this->actor, $wrong, new CustomerPaymentData($this->season, $people[0], $this->money('33000', $box), [
            $this->on($booked[0], '20000'), $this->on($booked[1], '13000'),
        ]), 'المبلغ الصحيح 33,000', $this->key());
        $pay($people[2], $this->money('23750', $bank, PaymentMethod::InstaPay), $this->on($booked[2], '23750'));
        $pay($people[3], $this->money('5000', $box, PaymentMethod::VodafoneCash), $this->on($booked[3], '5000'));
        $pay($people[4], $this->money('10000', $bank, PaymentMethod::BankTransfer), $this->on($booked[5], '10000'));

        $cancelled = $this->reservation($people[4], '1/4');
        $pay($people[4], $this->money('5000', $box), $this->on($cancelled, '5000'));
        $cancelled = app(ReservationService::class)->cancel($this->actor, $cancelled, 'غيّر رأيه');
        $refunds = app(RefundService::class);
        $refunds->setKeptAmount($this->actor, $cancelled, Money::parseNonNegative('500'), 'مصاريف إدارية', $cancelled->version);
        $refunds->refund($this->actor, RefundData::forReservation($cancelled, $this->money('3000', $box), 'إلغاء الحجز'), $this->key(), acceptDuplicate: true);
    }

    /**
     * One farm still gets money, one got 1,000 too much, one is paid in installments.
     *
     * @param  array{FarmOrder, FarmOrder, FarmOrder}  $orders
     */
    private function farmMoney(array $orders, FinancialAccount $box, FinancialAccount $bank): void
    {
        [$first, $second, $third] = $orders;
        $payments = app(PaymentService::class);
        $farms = app(FarmService::class);
        $pay = fn (FarmOrder $order, Movement $movement, AllocationLine $line) => $payments
            ->postFarmPayment($this->actor, new FarmPaymentData($this->season, $order->farm, $movement, [$line]), $this->key(), acceptDuplicate: true);

        $payments->postTransfer($this->actor, new TransferData($this->season, new Movement(Money::parsePositive('20000'), $box, null, BusinessDate::today()), $bank), $this->key());
        $pay($first, $this->money('60000', $bank, PaymentMethod::BankTransfer), $this->on($first, '60000'));
        $pay($second, $this->money('79000', $bank, PaymentMethod::BankTransfer), $this->on($second, '79000'));
        $installment = $farms->addInstallment($this->actor, $third, BusinessDate::today()->addWeek(), Money::parsePositive('30000'));
        $farms->addInstallment($this->actor, $third, BusinessDate::today()->addMonth(), Money::parsePositive('50000'));
        $pay($third, $this->money('20000', $box), new AllocationLine($installment, Money::parsePositive('20000')));

        foreach ([[OutflowCategory::Slaughtering, '4000', 'أجر الجزار'], [OutflowCategory::Other, '600', 'نقل الأبقار']] as [$category, $egp, $purpose]) {
            $payments->postOtherOutflow($this->actor, new OtherOutflowData($this->season, $category, $this->money($egp, $box), $purpose), $this->key(), acceptDuplicate: true);
        }
    }

    private function customer(int $number): Customer
    {
        $phone = "0100000000{$number}";

        return Customer::query()->matching($phone)->first()
            ?? app(CustomerService::class)->create($this->actor, "عميل تجريبي {$number}", [$phone]);
    }

    private function reservation(Customer $customer, string $share, ?string $beneficiary = null): Reservation
    {
        return app(ReservationService::class)->create($this->actor, $this->season, $customer, ShareFraction::parse($share), $beneficiary);
    }

    private function order(string $farmName, int $cows, string $pricePerKg): FarmOrder
    {
        $service = app(FarmService::class);
        $farm = Farm::query()->firstWhere('name', $farmName) ?? $service->createFarm($this->actor, $service->createOwner($this->actor, "صاحب {$farmName}"), $farmName);
        $service->setSeasonPurchasePrice($this->actor, $this->season, $farm, Money::parsePositive($pricePerKg), null, FarmSeasonPrice::forFarm($this->season->id, $farm->id)->version);

        return $service->createOrder($this->actor, $this->season, $farm, $cows);
    }

    private function cow(FarmOrder $order, string $tag, string $kg): Cow
    {
        return app(FarmService::class)->registerCow($this->actor, $order, $tag, WeightKg::parse($kg));
    }

    /** @param list<Reservation> $reservations */
    private function group(array $reservations, ?Cow $cow): void
    {
        $service = app(GroupAllocationService::class);
        $group = $service->createGroup($this->actor, $this->season);
        foreach ($reservations as $reservation) {
            $service->addMember($this->actor, $group, $reservation);
        }
        if ($cow !== null) {
            $service->assignCow($this->actor, $group, $cow);
        }
    }

    private function account(string $name, AccountKind $kind): FinancialAccount
    {
        return FinancialAccount::query()->firstWhere('name', $name)
            ?? app(AccountService::class)->create($this->actor, $name, $kind, Money::parsePositive('150000'), BusinessDate::today());
    }

    private function money(string $egp, FinancialAccount $account, PaymentMethod $method = PaymentMethod::Cash): Movement
    {
        return new Movement(Money::parsePositive($egp), $account, $method, BusinessDate::today());
    }

    private function on(Reservation|FarmOrder $target, string $egp): AllocationLine
    {
        return new AllocationLine($target, Money::parsePositive($egp));
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }
}
