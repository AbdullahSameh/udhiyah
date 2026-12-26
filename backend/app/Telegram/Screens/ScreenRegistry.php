<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Models\User;

final class ScreenRegistry
{
    public function show(User $user, ScreenCode $code, int $id = 0, int $page = 0): Message
    {
        $screen = app(match ($code) {
            ScreenCode::FindHelp => FindHelpScreen::class,
            ScreenCode::Pending => PendingScreen::class,
            ScreenCode::Menu => MainMenu::class,
            ScreenCode::Language => LanguageScreen::class,
            ScreenCode::Search => SearchScreen::class,
            ScreenCode::Customer => CustomerScreen::class,
            ScreenCode::CustomerReservations => CustomerReservationsScreen::class,
            ScreenCode::CustomerTransactions => CustomerTransactionsScreen::class,
            ScreenCode::Reservation => ReservationScreen::class,
            ScreenCode::Transaction => TransactionScreen::class,
            ScreenCode::Groups => GroupsScreen::class,
            ScreenCode::Group => GroupScreen::class,
            ScreenCode::Farms => FarmsScreen::class,
            ScreenCode::Farm => FarmScreen::class,
            ScreenCode::FarmOrder => FarmOrderScreen::class,
            ScreenCode::Cows => CowsScreen::class,
            ScreenCode::Cow => CowScreen::class,
            ScreenCode::Prices => PricesScreen::class,
            ScreenCode::Reports => ReportsScreen::class,
            ScreenCode::Seasons => SeasonsScreen::class,
            ScreenCode::OverviewReport => OverviewReport::class,
            ScreenCode::CustomerBalancesReport => CustomerBalancesReport::class,
            ScreenCode::FarmAccountsReport => FarmAccountsReport::class,
            ScreenCode::SeasonResultReport => SeasonResultReport::class,
            ScreenCode::CashFlowReport => CashFlowReport::class,
        });

        return $screen->show($user, $id, $page) ?? new Message(__('There is nothing here any more.'), [[Button::menu()]]);
    }
}
