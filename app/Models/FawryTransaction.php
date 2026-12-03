<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class FawryTransaction extends Model
{
    protected $fillable = [
        'fawry_machine_id',
        'transaction_date',
        'type',
        'wallet_type',
        'direction',
        'amount',
        'funding_source',
        'reference_type',
        'reference_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public static function typeLabels(): array
    {
        return [
            'collection' => 'تحصيل ظرف',
            'owner_deposit' => 'إيداع / رصيد ابتدائي',
            'owner_withdrawal' => 'مسحوبات شريك',
            'debt_payment' => 'سداد / تحصيل مديونية',
            'envelope_expense' => 'مصروف ظرف يومي',
            'cashout_to_main' => 'تحويل من كاش أوت للرئيسي',
            'cashout_withdraw' => 'تصفية كاش أوت للخزنة',
            'main_topup' => 'شحن الرصيد الرئيسي',
            'machine_expense' => 'مصروف / شحن من الماكينة',
            'transfer_out' => 'تحويل صادر بين ماكينتين',
            'transfer_in' => 'تحويل وارد بين ماكينتين',
        ];
    }

    public static function walletLabels(): array
    {
        return [
            'cashout' => 'كاش أوت',
            'main' => 'الرصيد الرئيسي',
        ];
    }

    public static function fundingSourceLabels(): array
    {
        return [
            'cash' => 'الخزنة (كاش)',
            'instapay' => 'إنستاباي',
            'wallet' => 'محفظة إلكترونية',
            'external' => 'تمويل خارجي / رصيد افتتاحي',
            'cashout' => 'كاش أوت (نفس الماكينة)',
            'machine' => 'تحويل من ماكينة أخرى',
        ];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(FawryMachine::class, 'fawry_machine_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function safeTransactions(): MorphMany
    {
        return $this->morphMany(SafeTransaction::class, 'reference');
    }
}
