<?php

namespace App\Observers;

use App\Models\BarEnvelope;
use App\Models\Debt;
use App\Services\SafeBalanceService;

class BarEnvelopeObserver
{
    public function __construct(
        protected SafeBalanceService $balanceService,
    ) {}

    public function saved(BarEnvelope $envelope): void
    {
        $envelope->syncSafeTransactions($this->balanceService, $envelope->bar_date, 'bar_deposit');
        $envelope->syncShortageDeduction($envelope->bar_date, 'ظرف البار');
        $envelope->syncFawryCollection(
            $envelope->bar_date,
            'bar',
            'ماكينة فوري - البار',
            'ظرف البار',
        );
        $envelope->syncEnvelopeExpenses(
            $envelope->bar_date,
            'ظرف البار',
            'bar',
            'ماكينة فوري - البار',
        );

        if ($envelope->debts_total > 0 && ! $envelope->debt_id) {
            $debt = Debt::create([
                'direction' => 'receivable',
                'type' => 'irregular_debt',
                'title' => 'مديونيات البار - ' . $envelope->bar_date->format('Y-m-d'),
                'creditor_or_debtor_name' => 'عملاء البار',
                'total_amount' => $envelope->debts_total,
                'remaining_amount' => $envelope->debts_total,
                'start_date' => $envelope->bar_date,
                'status' => 'active',
            ]);

            $envelope->debt_id = $debt->id;
            $envelope->saveQuietly();
        }
    }

    public function deleted(BarEnvelope $envelope): void
    {
        $envelope->deleteLinkedTransactions();
    }
}
