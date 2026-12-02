<?php

namespace App\Console\Commands;

use App\Models\BackupSetting;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--scheduled : Only run if scheduled backup is due according to system settings}';

    protected $description = 'Create a database backup and clean up old backups based on system retention settings';

    public function handle(BackupService $backupService): int
    {
        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled) {
            $setting = BackupSetting::current();
            if (! $backupService->isDueForScheduledBackup($setting)) {
                return self::SUCCESS;
            }
        }

        $lock = Cache::lock('audit-system:database-backup', 600);
        if (! $lock->get()) {
            $this->warn('Another backup process is already running.');
            return self::SUCCESS;
        }

        try {
            $trigger = $scheduled ? 'auto' : 'manual';
            $result = $backupService->createBackup($trigger);
            $this->info("Backup created successfully: {$result['filename']} ({$result['size']} bytes)");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Backup failed: {$e->getMessage()}");
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
