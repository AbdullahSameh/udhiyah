<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Illuminate\Database\QueryException;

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
