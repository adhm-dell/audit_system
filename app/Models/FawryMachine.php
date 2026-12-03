<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FawryMachine extends Model
{
    protected $fillable = [
        'name',
        'code',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public static function findOrCreateByCode(string $code, string $defaultName): self
    {
        return static::query()->firstOrCreate(
            ['code' => $code],
            ['name' => $defaultName, 'is_active' => true]
        );
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FawryTransaction::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function getCashoutBalanceAttribute(): float
    {
        return $this->computeWalletBalance('cashout');
    }

    public function getMainBalanceAttribute(): float
    {
        return $this->computeWalletBalance('main');
    }

    public function getTotalBalanceAttribute(): float
    {
        return round($this->cashout_balance + $this->main_balance, 2);
    }

    public function computeWalletBalance(string $walletType): float
    {
        $in = (float) $this->transactions()
            ->where('wallet_type', $walletType)
            ->where('direction', 'in')
            ->sum('amount');

        $out = (float) $this->transactions()
            ->where('wallet_type', $walletType)
            ->where('direction', 'out')
            ->sum('amount');

        return round($in - $out, 2);
    }
}
