<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class OwnerDeposit extends Model
{
    protected $fillable = [
        'owner_id',
        'cash_amount',
        'instapay_amount',
        'wallet_amount',
        'fawry_amount',
        'fawry_machine_id',
        'fawry_wallet_type',
        'deposit_date',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'deposit_date' => 'date',
            'cash_amount' => 'decimal:2',
            'instapay_amount' => 'decimal:2',
            'wallet_amount' => 'decimal:2',
            'fawry_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (OwnerDeposit $deposit): void {
            if (floatval($deposit->fawry_amount ?? 0) <= 0) {
                $deposit->fawry_machine_id = null;
                $deposit->fawry_wallet_type = null;
            } else {
                $deposit->fawry_wallet_type = in_array($deposit->fawry_wallet_type, ['main', 'cashout'], true)
                    ? $deposit->fawry_wallet_type
                    : 'main';
                if (empty($deposit->fawry_machine_id)) {
                    $deposit->fawry_machine_id = FawryMachine::findOrCreateByCode('reception', 'ماكينة فوري - الريسبشن')->id;
                }
            }
        });
    }

    public function getTotalAmountAttribute(): float
    {
        return $this->cash_amount + $this->instapay_amount + $this->wallet_amount + $this->fawry_amount;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function fawryMachine(): BelongsTo
    {
        return $this->belongsTo(FawryMachine::class);
    }

    public function fawryTransactions(): MorphMany
    {
        return $this->morphMany(FawryTransaction::class, 'reference');
    }
}
