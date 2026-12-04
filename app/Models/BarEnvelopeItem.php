<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarEnvelopeItem extends Model
{
    protected $fillable = [
        'bar_envelope_id',
        'category',
        'amount',
        'employee_id',
        'paid_to',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public static function categoryLabels(): array
    {
        return DailyEnvelopeItem::categoryLabels();
    }

    public function getCategoryLabelAttribute(): string
    {
        return static::categoryLabels()[$this->category] ?? $this->category;
    }

    public function barEnvelope(): BelongsTo
    {
        return $this->belongsTo(BarEnvelope::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
