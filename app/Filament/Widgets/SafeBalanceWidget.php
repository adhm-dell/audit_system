<?php

namespace App\Filament\Widgets;

use App\Models\BarEnvelope;
use App\Models\DailyEnvelope;
use App\Services\SafeBalanceService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SafeBalanceWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $service = app(SafeBalanceService::class);
        $cash = $service->getCashBalance();
        $instapay = $service->getInstapayBalance();
        $wallet = $service->getWalletBalance();
        $fawry = $service->getFawryBalance();
        $digitalTotal = $service->getDigitalBalance();
        $digitalAdjustment = round($digitalTotal - ($instapay + $wallet + $fawry), 2);
        $total = $cash + $digitalTotal;

        $receptionCash = (float) DailyEnvelope::sum('cash_total');
        $barCash = (float) BarEnvelope::sum('cash_total');
        $receptionNetwork = (float) DailyEnvelope::sum('network_total');
        $barNetwork = (float) BarEnvelope::sum('network_total');

        $cashDescription = 'محصّل: ' . number_format($receptionCash, 2) . ' ريسبشن + ' . number_format($barCash, 2) . ' بار';
        $totalDescription = 'شبكة محصّلة: ' . number_format($receptionNetwork, 2) . ' ريسبشن + ' . number_format($barNetwork, 2) . ' بار';
        if ($digitalAdjustment != 0.0) {
            $totalDescription .= ' | تسويات: ' . number_format($digitalAdjustment, 2) . ' ج.م';
        }

        return [
            Stat::make('رصيد الكاش', number_format($cash, 2) . ' ج.م')
                ->description($cashDescription)
                ->color($cash >= 0 ? 'success' : 'danger')
                ->icon('heroicon-o-banknotes'),

            Stat::make('رصيد إنستاباي', number_format($instapay, 2) . ' ج.م')
                ->color($instapay >= 0 ? 'info' : 'danger')
                ->icon('heroicon-o-arrows-right-left'),

            Stat::make('رصيد المحفظة', number_format($wallet, 2) . ' ج.م')
                ->color($wallet >= 0 ? 'warning' : 'danger')
                ->icon('heroicon-o-device-phone-mobile'),

            Stat::make('رصيد فوري', number_format($fawry, 2) . ' ج.م')
                ->color($fawry >= 0 ? 'primary' : 'danger')
                ->icon('heroicon-o-credit-card'),

            Stat::make('الإجمالي', number_format($total, 2) . ' ج.م')
                ->description($totalDescription)
                ->color($total >= 0 ? 'success' : 'danger')
                ->icon('heroicon-o-building-library'),
        ];
    }
}
