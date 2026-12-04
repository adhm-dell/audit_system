<?php

namespace App\Observers;

use App\Models\DailyEnvelopeItem;
use App\Models\Expense;

class DailyEnvelopeItemObserver
{
    public function saved(DailyEnvelopeItem $item): void
    {
        $item->dailyEnvelope?->recalculate();
    }

    public function deleted(DailyEnvelopeItem $item): void
    {
        Expense::where('reference_type', DailyEnvelopeItem::class)
            ->where('reference_id', $item->id)
            ->delete();

        $item->dailyEnvelope?->recalculate();
    }
}
