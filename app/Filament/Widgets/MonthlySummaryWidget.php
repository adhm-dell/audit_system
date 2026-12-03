<?php

namespace App\Filament\Widgets;

use App\Models\Expense;
use App\Models\OwnerWithdrawal;
use App\Models\DailyEnvelope;
use App\Models\BarEnvelope;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class MonthlySummaryWidget extends BaseWidget
{
    protected static ?int $sort = 2;

    protected function getStats(): array
    {
        $startOfMonth = Carbon::now()->startOfMonth();
        $endOfMonth = Carbon::now()->endOfMonth();

        $totalWithdrawals = OwnerWithdrawal::whereBetween('withdrawal_date', [$startOfMonth, $endOfMonth])
            ->sum(DB::raw('COALESCE(cash_amount, 0) + COALESCE(instapay_amount, 0) + COALESCE(wallet_amount, 0) + COALESCE(fawry_amount, 0)'));

        $totalExpenses = Expense::whereBetween('expense_date', [$startOfMonth, $endOfMonth])
            ->sum(DB::raw('COALESCE(NULLIF(COALESCE(cash_amount, 0) + COALESCE(instapay_amount, 0) + COALESCE(wallet_amount, 0) + COALESCE(fawry_amount, 0), 0), amount, 0)'));

        $gymDeposits = DailyEnvelope::whereBetween('envelope_date', [$startOfMonth, $endOfMonth])
            ->sum('net_cash_to_safe') + DailyEnvelope::whereBetween('envelope_date', [$startOfMonth, $endOfMonth])->sum('net_digital');

        $barDeposits = BarEnvelope::whereBetween('bar_date', [$startOfMonth, $endOfMonth])
            ->sum('net_cash_to_safe') + BarEnvelope::whereBetween('bar_date', [$startOfMonth, $endOfMonth])->sum('net_digital');

        return [
            Stat::make('مسحوبات الشهر', number_format($totalWithdrawals, 2) . ' ج.م')
                ->description('إجمالي مسحوبات الشركاء')
                ->descriptionIcon('heroicon-m-user-group')
                ->color('warning')
                ->icon('heroicon-o-arrow-up-tray'),

            Stat::make('مصاريف الشهر', number_format($totalExpenses, 2) . ' ج.م')
                ->description('إجمالي المصاريف')
                ->descriptionIcon('heroicon-m-wrench-screwdriver')
                ->color('danger')
                ->icon('heroicon-o-receipt-percent'),

            Stat::make('إيداعات الجيم', number_format($gymDeposits, 2) . ' ج.م')
                ->description('كاش + شبكة')
                ->color('success')
                ->icon('heroicon-o-arrow-down-tray'),

            Stat::make('إيداعات البار', number_format($barDeposits, 2) . ' ج.م')
                ->description('كاش + شبكة')
                ->color('success')
                ->icon('heroicon-o-building-storefront'),
        ];
    }
}
