<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Expense extends Model
{
    protected $fillable = [
        'expense_date',
        'title',
        'category',
        'amount',
        'cash_amount',
        'instapay_amount',
        'wallet_amount',
        'fawry_amount',
        'fawry_machine_id',
        'employee_id',
        'paid_to',
        'attachment_path',
        'notes',
        'reference_type',
        'reference_id',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'instapay_amount' => 'decimal:2',
            'wallet_amount' => 'decimal:2',
            'fawry_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Expense $expense): void {
            $splitTotal = $expense->total_amount;
            if ($splitTotal <= 0 && (float) ($expense->amount ?? 0) > 0) {
                $amt = (float) $expense->amount;
                $expense->cash_amount = $amt;
            } else {
                $expense->amount = $splitTotal;
            }

            if (floatval($expense->fawry_amount ?? 0) <= 0) {
                $expense->fawry_machine_id = null;
            }
        });
    }

    public function getTotalAmountAttribute(): float
    {
        return round(
            (float) ($this->cash_amount ?? 0)
            + (float) ($this->instapay_amount ?? 0)
            + (float) ($this->wallet_amount ?? 0)
            + (float) ($this->fawry_amount ?? 0),
            2
        );
    }

    // ── Labels (Arabic) ──
    public static function categoryLabels(): array
    {
        return [
            'construction' => 'إنشاءات',
            'equipment' => 'معدات',
            'maintenance' => 'صيانة',
            'renovation' => 'تجديد',
            'utilities' => 'مرافق',
            'electricity' => 'شحن كهرباء',
            'worker_wages' => 'أجور عمال',
            'employee_advance' => 'سلفة موظف',
            'salary' => 'راتب',
            'operational' => 'مصروفات تشغيل',
            'other' => 'أخرى',
        ];
    }

    public function getCategoryLabelAttribute(): string
    {
        return static::categoryLabels()[$this->category] ?? $this->category;
    }

    public function getSourceLabelAttribute(): string
    {
        return match ($this->reference_type) {
            DailyEnvelopeItem::class => 'ظرف الريسبشن',
            BarEnvelopeItem::class => 'ظرف البار',
            default => 'مصروف مباشر',
        };
    }

    // ── Relations ──
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
    public function safeTransactions(): MorphMany
    {
        return $this->morphMany(SafeTransaction::class, 'reference');
    }

    public function fawryTransactions(): MorphMany
    {
        return $this->morphMany(FawryTransaction::class, 'reference');
    }

    public function fawryMachine(): BelongsTo
    {
        return $this->belongsTo(FawryMachine::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
