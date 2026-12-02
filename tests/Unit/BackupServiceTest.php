<?php

namespace Tests\Unit;

use App\Models\BackupSetting;
use App\Services\BackupService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_backup_respects_enabled_flag(): void
    {
        $service = app(BackupService::class);
        $setting = new BackupSetting([
            'is_enabled' => false,
            'frequency' => 'hourly',
        ]);

        $this->assertFalse($service->isDueForScheduledBackup($setting, Carbon::parse('2026-12-01 10:00:00')));
    }

    public function test_daily_scheduled_backup_triggers_after_configured_time(): void
    {
        $service = app(BackupService::class);
        $setting = new BackupSetting([
            'is_enabled' => true,
            'frequency' => 'daily',
            'backup_time' => '02:00',
            'last_backup_at' => Carbon::parse('2026-11-30 02:01:00'),
        ]);

        // Before 02:00 on Dec 1 -> not due yet
        $this->assertFalse($service->isDueForScheduledBackup($setting, Carbon::parse('2026-12-01 01:59:00')));
        // At 02:00 on Dec 1 -> due
        $this->assertTrue($service->isDueForScheduledBackup($setting, Carbon::parse('2026-12-01 02:00:00')));
    }

    public function test_hourly_every_6_and_12_hour_slots(): void
    {
        $service = app(BackupService::class);

        $hourly = new BackupSetting([
            'is_enabled' => true,
            'frequency' => 'hourly',
            'last_backup_at' => Carbon::parse('2026-12-01 09:05:00'),
        ]);
        $this->assertFalse($service->isDueForScheduledBackup($hourly, Carbon::parse('2026-12-01 09:59:00')));
        $this->assertTrue($service->isDueForScheduledBackup($hourly, Carbon::parse('2026-12-01 10:00:00')));

        $sixHour = new BackupSetting([
            'is_enabled' => true,
            'frequency' => 'every_6_hours',
            'last_backup_at' => Carbon::parse('2026-12-01 06:01:00'),
        ]);
        $this->assertFalse($service->isDueForScheduledBackup($sixHour, Carbon::parse('2026-12-01 11:59:00')));
        $this->assertTrue($service->isDueForScheduledBackup($sixHour, Carbon::parse('2026-12-01 12:00:00')));
    }

    public function test_weekly_and_monthly_schedules(): void
    {
        $service = app(BackupService::class);

        // 2026-12-04 is Friday (dayOfWeek = 5)
        $weekly = new BackupSetting([
            'is_enabled' => true,
            'frequency' => 'weekly',
            'day_of_week' => 5,
            'backup_time' => '03:00',
            'last_backup_at' => Carbon::parse('2026-11-27 03:05:00'),
        ]);
        $this->assertFalse($service->isDueForScheduledBackup($weekly, Carbon::parse('2026-12-04 02:59:00')));
        $this->assertTrue($service->isDueForScheduledBackup($weekly, Carbon::parse('2026-12-04 03:00:00')));

        $monthly = new BackupSetting([
            'is_enabled' => true,
            'frequency' => 'monthly',
            'day_of_month' => 15,
            'backup_time' => '04:00',
            'last_backup_at' => Carbon::parse('2026-11-15 04:02:00'),
        ]);
        $this->assertFalse($service->isDueForScheduledBackup($monthly, Carbon::parse('2026-12-15 03:59:00')));
        $this->assertTrue($service->isDueForScheduledBackup($monthly, Carbon::parse('2026-12-15 04:00:00')));
    }

    public function test_path_traversal_is_blocked_in_backup_resolution(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('backups/backup_test_manual.dump', 'dummy');
        Storage::disk('local')->put('secret.txt', 'secret');

        $service = app(BackupService::class);

        $this->assertNull($service->resolveBackupPath('../secret.txt'));
        $this->assertNull($service->resolveBackupPath('backups/backup_test_manual.dump'));
        $this->assertNotNull($service->resolveBackupPath('backup_test_manual.dump'));
        $this->assertFalse($service->deleteBackup('../secret.txt'));
        $this->assertTrue(Storage::disk('local')->exists('secret.txt'));
    }

    public function test_cleanup_enforces_max_backups(): void
    {
        Storage::fake('local');
        $service = app(BackupService::class);

        foreach (range(1, 5) as $i) {
            $path = "backups/backup_test_2026-12-0{$i}_02-00-00_auto.dump";
            Storage::disk('local')->put($path, "data-{$i}");
            touch(Storage::disk('local')->path($path), now()->subDays(10 - $i)->getTimestamp());
        }

        $deleted = $service->cleanupOldBackups(365, 2);

        $this->assertSame(3, $deleted);
        $this->assertCount(2, $service->listBackups());
    }
}
