<?php

namespace App\Observers;

use App\Models\DailyEnvelope;
use App\Services\SafeBalanceService;

class DailyEnvelopeObserver
{
    public function __construct(
        protected SafeBalanceService $balanceService,
    ) {}

    public function saved(DailyEnvelope $envelope): void
    {
        $envelope->syncSafeTransactions($this->balanceService, $envelope->envelope_date, 'daily_deposit');
        $envelope->syncShortageDeduction($envelope->envelope_date, 'الظرف اليومي');
        $envelope->syncFawryCollection(
            $envelope->envelope_date,
            'reception',
            'ماكينة فوري - الريسبشن',
            'ظرف الريسبشن',
        );
    }

    public function deleted(DailyEnvelope $envelope): void
    {
        $envelope->deleteLinkedTransactions();
    }
}
