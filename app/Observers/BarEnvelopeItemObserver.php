<?php

namespace App\Observers;

use App\Models\BarEnvelopeItem;
use App\Models\Expense;

class BarEnvelopeItemObserver
{
    public function saved(BarEnvelopeItem $item): void
    {
        $item->barEnvelope?->recalculate();
    }

    public function deleted(BarEnvelopeItem $item): void
    {
        Expense::where('reference_type', BarEnvelopeItem::class)
            ->where('reference_id', $item->id)
            ->delete();

        $item->barEnvelope?->recalculate();
    }
}
