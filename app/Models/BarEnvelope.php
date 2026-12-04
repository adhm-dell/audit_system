<?php

namespace App\Models;

use App\Models\Concerns\HasEnvelopeAdjustments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'expenses_total',
        'expenses_paid_from',
        'digital_channel',
        'expenses_already_deducted',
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
            'expenses_total' => 'decimal:2',
            'expenses_already_deducted' => 'boolean',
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

        static::deleting(function (BarEnvelope $envelope) {
            $envelope->deleteItemExpenses(BarEnvelopeItem::class);
        });
    }

    public function recalculate(): void
    {
        $this->expenses_total = $this->items()->sum('amount');
        $this->normalizeAdjustments();
        $this->computeNetValues();
        $this->saveQuietly();

        event('eloquent.saved: App\Models\BarEnvelope', $this);
    }

    public function computeNetValues(): void
    {
        $this->computeEnvelopeNetValues();
    }

    public function items(): HasMany
    {
        return $this->hasMany(BarEnvelopeItem::class);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class, 'debt_id');
    }
}
