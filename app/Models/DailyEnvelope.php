<?php

namespace App\Models;

use App\Models\Concerns\HasEnvelopeAdjustments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyEnvelope extends Model
{
    use HasEnvelopeAdjustments;

    protected $fillable = [
        'envelope_date',
        'cash_total',
        'network_instapay_total',
        'network_wallet_total',
        'network_fawry_total',
        'network_total',
        'digital_channel',
        'expenses_total',
        'expenses_paid_from',
        'expenses_already_deducted',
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
            'envelope_date' => 'date',
            'cash_total' => 'decimal:2',
            'network_instapay_total' => 'decimal:2',
            'network_wallet_total' => 'decimal:2',
            'network_fawry_total' => 'decimal:2',
            'network_total' => 'decimal:2',
            'expenses_total' => 'decimal:2',
            'shortage_amount' => 'decimal:2',
            'surplus_amount' => 'decimal:2',
            'net_cash_to_safe' => 'decimal:2',
            'net_digital' => 'decimal:2',
            'expenses_already_deducted' => 'boolean',
        ];
    }

    // ── Boot: auto-compute net values ──
    protected static function booted(): void
    {
        static::saving(function (DailyEnvelope $envelope) {
            $envelope->network_total = (float) $envelope->network_instapay_total
                + (float) $envelope->network_wallet_total
                + (float) $envelope->network_fawry_total;
            $envelope->normalizeAdjustments();
            $envelope->computeNetValues();
        });
    }

    public function recalculate(): void
    {
        $this->expenses_total = $this->items()->sum('amount');
        $this->normalizeAdjustments();
        $this->computeNetValues();
        $this->saveQuietly();

        // Let observer handle recreating the transactions
        event('eloquent.saved: App\Models\DailyEnvelope', $this);
    }

    public function computeNetValues(): void
    {
        $cashNet = (float) $this->cash_total;
        $digitalNet = (float) $this->network_total;

        if (! $this->expenses_already_deducted) {
            if ($this->expenses_paid_from === 'cash') {
                $cashNet -= (float) $this->expenses_total;
            } else {
                $digitalNet -= (float) $this->expenses_total;
            }
        }

        [$this->net_cash_to_safe, $this->net_digital] = $this->applyAdjustmentOffsets($cashNet, $digitalNet);
    }

    // ── Relations ──
    public function items(): HasMany
    {
        return $this->hasMany(DailyEnvelopeItem::class);
    }
}
