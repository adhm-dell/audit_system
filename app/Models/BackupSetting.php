<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupSetting extends Model
{
    protected $fillable = [
        'is_enabled',
        'frequency',
        'backup_time',
        'day_of_week',
        'day_of_month',
        'retention_days',
        'max_backups',
        'last_backup_at',
        'last_backup_status',
        'last_backup_message',
        'last_backup_file',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'day_of_week' => 'integer',
            'day_of_month' => 'integer',
            'retention_days' => 'integer',
            'max_backups' => 'integer',
            'last_backup_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return static::query()->first() ?? static::query()->create([
            'is_enabled' => true,
            'frequency' => 'daily',
            'backup_time' => '02:00',
            'day_of_week' => 5,
            'day_of_month' => 1,
            'retention_days' => 30,
            'max_backups' => 30,
        ]);
    }

    public static function frequencyOptions(): array
    {
        return [
            'hourly' => 'كل ساعة',
            'every_6_hours' => 'كل 6 ساعات',
            'every_12_hours' => 'كل 12 ساعة',
            'daily' => 'يومياً',
            'weekly' => 'أسبوعياً',
            'monthly' => 'شهرياً',
        ];
    }

    public static function dayOfWeekOptions(): array
    {
        return [
            6 => 'السبت',
            0 => 'الأحد',
            1 => 'الإثنين',
            2 => 'الثلاثاء',
            3 => 'الأربعاء',
            4 => 'الخميس',
            5 => 'الجمعة',
        ];
    }
}
