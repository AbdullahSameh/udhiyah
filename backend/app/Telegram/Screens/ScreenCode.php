<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Groups\CowGroup;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use Illuminate\Database\Eloquent\Model;

/** The value is part of the data of a button. */
enum ScreenCode: string
{
    case FindHelp = 'help';
    case Pending = 'pend';
    case Menu = 'menu';
    case Language = 'lang';
    case Search = 'find';
    case Customer = 'cus';
    case CustomerReservations = 'cusr';
    case CustomerTransactions = 'cust';
    case Reservation = 'res';
    case Transaction = 'tx';
    case Groups = 'grps';
    case Group = 'grp';
    case Farms = 'farms';
    case Farm = 'farm';
    case FarmOrder = 'ord';
    case Cows = 'cows';
    case Cow = 'cow';
    case Prices = 'price';
    case Reports = 'rep';
    case Seasons = 'seas';
    case OverviewReport = 'rov';
    case CustomerBalancesReport = 'rbal';
    case FarmAccountsReport = 'rfarm';
    case SeasonResultReport = 'rres';
    case CashFlowReport = 'rcash';

    /** The screen that shows one record. */
    public static function forRecord(Model $record): ?self
    {
        return match (true) {
            $record instanceof Customer => self::Customer,
            $record instanceof Reservation => self::Reservation,
            $record instanceof FinancialTransaction => self::Transaction,
            $record instanceof CowGroup => self::Group,
            $record instanceof Farm => self::Farm,
            $record instanceof FarmOrder => self::FarmOrder,
            $record instanceof Cow => self::Cow,
            $record instanceof Season => self::Prices,
            default => null,
        };
    }
}
