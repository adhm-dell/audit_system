<?php

namespace App\Models;

use App\Models\Concerns\HasEnvelopeAdjustments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarEnvelope extends Model
{
    use HasEnvelopeAdjustments;

    protected $fillable = [
        'bar_date',
        'cash_total',
        'network_instapay_total',
        'network_wallet_total',
        'network_fawry_total',
        'network_total',
        'debts_total',
        'debt_id',
        'shortage_amount',
        'shortage_source',
        'shortage_employee_id',
        'surplus_amount',
        'surplus_source',
        'net_cash_to_safe',
        'net_digital',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'bar_date' => 'date',
            'cash_total' => 'decimal:2',
            'network_instapay_total' => 'decimal:2',
            'network_wallet_total' => 'decimal:2',
            'network_fawry_total' => 'decimal:2',
            'network_total' => 'decimal:2',
            'debts_total' => 'decimal:2',
            'shortage_amount' => 'decimal:2',
            'surplus_amount' => 'decimal:2',
            'net_cash_to_safe' => 'decimal:2',
            'net_digital' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BarEnvelope $envelope) {
            $envelope->network_total = (float) $envelope->network_instapay_total
                + (float) $envelope->network_wallet_total
                + (float) $envelope->network_fawry_total;
            $envelope->normalizeAdjustments();
            $envelope->computeNetValues();
        });
    }

    public function computeNetValues(): void
    {
        [$this->net_cash_to_safe, $this->net_digital] = $this->applyAdjustmentOffsets(
            (float) $this->cash_total,
            (float) $this->network_total,
        );
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class, 'debt_id');
    }
}
