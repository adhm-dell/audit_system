<?php

namespace App\Providers;

use App\Models\Expense;
use App\Models\DailyEnvelope;
use App\Models\DailyEnvelopeItem;
use App\Models\BarEnvelope;
use App\Models\BarEnvelopeItem;
use App\Models\DebtPayment;
use App\Models\OwnerWithdrawal;
use App\Models\OwnerDeposit;
use App\Observers\ExpenseObserver;
use App\Observers\DailyEnvelopeObserver;
use App\Observers\DailyEnvelopeItemObserver;
use App\Observers\BarEnvelopeItemObserver;
use App\Observers\BarEnvelopeObserver;
use App\Observers\DebtPaymentObserver;
use App\Observers\OwnerWithdrawalObserver;
use App\Observers\OwnerDepositObserver;
use App\Services\DebtService;
use App\Services\FawryService;
use App\Services\NotificationService;
use App\Services\SafeBalanceService;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SafeBalanceService::class);
        $this->app->singleton(FawryService::class);
        $this->app->singleton(DebtService::class);
        $this->app->singleton(NotificationService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register model observers
        DailyEnvelope::observe(DailyEnvelopeObserver::class);
        DailyEnvelopeItem::observe(DailyEnvelopeItemObserver::class);
        BarEnvelope::observe(BarEnvelopeObserver::class);
        BarEnvelopeItem::observe(BarEnvelopeItemObserver::class);
        OwnerWithdrawal::observe(OwnerWithdrawalObserver::class);
        OwnerDeposit::observe(OwnerDepositObserver::class);
        Expense::observe(ExpenseObserver::class);
        DebtPayment::observe(DebtPaymentObserver::class);

        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Failsafe: Ensure admin user exists for fresh installations
        if (! $this->app->runningInConsole()) {
            try {
                if (\App\Models\User::count() === 0) {
                    \App\Models\User::create([
                        'name' => 'Admin',
                        'email' => 'admin@admin.com',
                        'password' => 'adminadmin',
                        'role' => 'owner_admin',
                        'is_active' => true,
                    ]);
                }
            } catch (\Throwable $e) {
                // Ignore if tables don't exist yet
            }
        }
    }
}
