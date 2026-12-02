<?php

namespace App\Services;

use App\Models\BackupSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class BackupService
{
    public const BACKUP_DIRECTORY = 'backups';

    public const ALLOWED_EXTENSIONS = ['.dump', '.sql', '.sql.gz', '.sqlite'];

    /**
     * Create a database backup and apply retention cleanup.
     *
     * @return array{filename: string, path: string, relative_path: string, size: int}
     */
    public function createBackup(string $trigger = 'manual'): array
    {
        $setting = BackupSetting::current();

        try {
            $disk = Storage::disk('local');
            if (! $disk->exists(self::BACKUP_DIRECTORY)) {
                $disk->makeDirectory(self::BACKUP_DIRECTORY);
            }

            $connectionName = config('database.default');
            $connection = config("database.connections.{$connectionName}", []);
            $driver = $connection['driver'] ?? $connectionName;
            $timestamp = now()->format('Y-m-d_H-i-s');
            $safeTrigger = preg_replace('/[^a-zA-Z0-9_-]/', '', $trigger) ?: 'manual';

            if ($driver === 'pgsql') {
                $dbName = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) ($connection['database'] ?? 'database'));
                $filename = "backup_{$dbName}_{$timestamp}_{$safeTrigger}.dump";
                $targetPath = $disk->path(self::BACKUP_DIRECTORY . '/' . $filename);
                $tempPath = $targetPath . '.tmp';

                $this->runPgDump($connection, $tempPath);

                if (! file_exists($tempPath) || filesize($tempPath) === 0) {
                    @unlink($tempPath);
                    throw new RuntimeException('ملف النسخة الاحتياطية الناتج فارغ أو غير موجود.');
                }

                rename($tempPath, $targetPath);
            } elseif ($driver === 'sqlite') {
                $dbPath = DB::connection()->getDatabaseName();
                if (! $dbPath || $dbPath === ':memory:' || ! file_exists($dbPath)) {
                    throw new RuntimeException('ملف قاعدة بيانات SQLite غير موجود.');
                }

                $filename = "backup_sqlite_{$timestamp}_{$safeTrigger}.sqlite";
                $targetPath = $disk->path(self::BACKUP_DIRECTORY . '/' . $filename);
                if (! copy($dbPath, $targetPath)) {
                    throw new RuntimeException('فشل نسخ ملف قاعدة البيانات.');
                }
            } else {
                throw new RuntimeException("نوع قاعدة البيانات ({$driver}) غير مدعوم للنسخ الاحتياطي التلقائي.");
            }

            $size = filesize($targetPath) ?: 0;

            if ($safeTrigger !== 'pre_restore') {
                $this->cleanupOldBackups($setting->retention_days, $setting->max_backups);
            }

            $setting->forceFill([
                'last_backup_at' => now(),
                'last_backup_status' => 'success',
                'last_backup_message' => "تم إنشاء النسخة ({$filename}) بنجاح.",
                'last_backup_file' => $filename,
            ])->save();

            return [
                'filename' => $filename,
                'path' => $targetPath,
                'relative_path' => self::BACKUP_DIRECTORY . '/' . $filename,
                'size' => $size,
            ];
        } catch (Throwable $e) {
            $setting->forceFill([
                'last_backup_at' => now(),
                'last_backup_status' => 'failed',
                'last_backup_message' => mb_substr($e->getMessage(), 0, 1000),
            ])->save();

            throw $e;
        }
    }

    /**
     * Restore a database backup from an uploaded or stored file path.
     */
    public function restoreBackup(string $filePath): void
    {
        if (! file_exists($filePath) || filesize($filePath) === 0) {
            throw new RuntimeException('ملف النسخة الاحتياطية غير موجود أو فارغ.');
        }

        $connectionName = config('database.default');
        $connection = config("database.connections.{$connectionName}", []);
        $driver = $connection['driver'] ?? $connectionName;

        if ($driver !== 'pgsql') {
            throw new RuntimeException("الاستعادة التلقائية تدعم PostgreSQL فقط في وضع الإنتاج (الحالي: {$driver}).");
        }

        $lowerName = strtolower($filePath);
        if (
            ! str_ends_with($lowerName, '.dump')
            && ! str_ends_with($lowerName, '.sql')
            && ! str_ends_with($lowerName, '.sql.gz')
        ) {
            throw new RuntimeException('صيغة الملف غير مدعومة. الصيغ المدعومة: .dump, .sql, .sql.gz');
        }

        // Preserve current backup settings before restoring older snapshots
        $savedSettings = BackupSetting::current()->only([
            'is_enabled',
            'frequency',
            'backup_time',
            'day_of_week',
            'day_of_month',
            'retention_days',
            'max_backups',
        ]);

        // Safety snapshot before destructive restore
        try {
            $this->createBackup('pre_restore');
        } catch (Throwable) {
            // Continue restore even if current DB is empty/broken
        }

        DB::disconnect();
        DB::purge();

        try {
            if (str_ends_with($lowerName, '.dump')) {
                $this->runPgRestore($connection, $filePath);
            } elseif (str_ends_with($lowerName, '.sql.gz')) {
                $tempSql = $filePath . '.restoring.sql';
                try {
                    $this->decompressGzip($filePath, $tempSql);
                    $this->runPsqlFile($connection, $tempSql);
                } finally {
                    @unlink($tempSql);
                }
            } else {
                $this->runPsqlFile($connection, $filePath);
            }

            // Ensure any post-backup migrations (including backup_settings) are present
            Artisan::call('migrate', ['--force' => true]);

            $setting = BackupSetting::current();
            $setting->forceFill($savedSettings)->save();
        } finally {
            DB::reconnect();
        }
    }

    /**
     * List available backups sorted newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listBackups(): array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::BACKUP_DIRECTORY)) {
            return [];
        }

        return collect($disk->files(self::BACKUP_DIRECTORY))
            ->filter(fn (string $file): bool => $this->isAllowedBackupFile($file))
            ->map(function (string $file) use ($disk): array {
                $name = basename($file);
                $bytes = $disk->size($file);
                $timestamp = $disk->lastModified($file);

                return [
                    'name' => $name,
                    'path' => $file,
                    'type' => $this->detectBackupTriggerLabel($name),
                    'format' => strtoupper(ltrim($this->detectExtension($name), '.')),
                    'size_bytes' => $bytes,
                    'size' => $this->formatBytes($bytes),
                    'timestamp' => $timestamp,
                    'date' => date('Y-m-d H:i:s', $timestamp),
                ];
            })
            ->sortByDesc('timestamp')
            ->values()
            ->all();
    }

    /**
     * Resolve a backup filename safely inside the backups directory.
     */
    public function resolveBackupPath(string $filename): ?string
    {
        $safeName = basename($filename);
        if ($safeName === '' || $safeName !== $filename || ! $this->isAllowedBackupFile($safeName)) {
            return null;
        }

        $relativePath = self::BACKUP_DIRECTORY . '/' . $safeName;
        $disk = Storage::disk('local');

        return $disk->exists($relativePath) ? $disk->path($relativePath) : null;
    }

    /**
     * Delete a specific backup file safely by basename.
     */
    public function deleteBackup(string $filename): bool
    {
        $safeName = basename($filename);
        if ($safeName === '' || $safeName !== $filename || ! $this->isAllowedBackupFile($safeName)) {
            return false;
        }

        $relativePath = self::BACKUP_DIRECTORY . '/' . $safeName;
        $disk = Storage::disk('local');

        if (! $disk->exists($relativePath)) {
            return false;
        }

        return $disk->delete($relativePath);
    }

    /**
     * Remove backups older than retentionDays or exceeding maxBackups.
     */
    public function cleanupOldBackups(?int $retentionDays = null, ?int $maxBackups = null): int
    {
        $setting = BackupSetting::current();
        $retentionDays ??= $setting->retention_days;
        $maxBackups ??= $setting->max_backups;

        $disk = Storage::disk('local');
        if (! $disk->exists(self::BACKUP_DIRECTORY)) {
            return 0;
        }

        $files = collect($disk->files(self::BACKUP_DIRECTORY))
            ->filter(fn (string $file): bool => $this->isAllowedBackupFile($file))
            ->map(fn (string $file): array => [
                'path' => $file,
                'modified' => $disk->lastModified($file),
            ])
            ->sortBy('modified')
            ->values();

        $deleted = 0;

        if ($retentionDays > 0) {
            $cutoff = now()->subDays($retentionDays)->getTimestamp();
            $files = $files->filter(function (array $entry) use ($cutoff, $disk, &$deleted): bool {
                if ($entry['modified'] < $cutoff) {
                    if ($disk->delete($entry['path'])) {
                        $deleted++;
                    }
                    return false;
                }
                return true;
            })->values();
        }

        if ($maxBackups > 0 && $files->count() > $maxBackups) {
            $excessCount = $files->count() - $maxBackups;
            for ($i = 0; $i < $excessCount; $i++) {
                if ($disk->delete($files[$i]['path'])) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Determine whether an automatic scheduled backup should run now.
     */
    public function isDueForScheduledBackup(BackupSetting $setting, ?Carbon $now = null): bool
    {
        if (! $setting->is_enabled) {
            return false;
        }

        $now ??= now();

        // Throttle repeated retries for at least 15 minutes after a failure
        if ($setting->last_backup_status === 'failed' && $setting->last_backup_at?->gt($now->copy()->subMinutes(15))) {
            return false;
        }

        $scheduledSlot = $this->resolveCurrentScheduledSlot($setting, $now);

        if ($setting->last_backup_at !== null) {
            return $setting->last_backup_at->lt($scheduledSlot);
        }

        $reference = $setting->updated_at ?? $setting->created_at ?? $now->copy()->subMinute();

        return $scheduledSlot->gte($reference);
    }

    protected function resolveCurrentScheduledSlot(BackupSetting $setting, Carbon $now): Carbon
    {
        [$hour, $minute] = $this->parseTime($setting->backup_time);

        return match ($setting->frequency) {
            'hourly' => $now->copy()->startOfHour(),
            'every_6_hours' => $now->copy()->setTime((int) floor($now->hour / 6) * 6, 0, 0),
            'every_12_hours' => $now->copy()->setTime((int) floor($now->hour / 12) * 12, 0, 0),
            'weekly' => (function () use ($now, $setting, $hour, $minute): Carbon {
                $targetDow = max(0, min(6, (int) ($setting->day_of_week ?? 5)));
                $slot = $now->copy()->setTime($hour, $minute, 0);
                while ($slot->dayOfWeek !== $targetDow || $slot->gt($now)) {
                    $slot->subDay();
                }
                return $slot;
            })(),
            'monthly' => (function () use ($now, $setting, $hour, $minute): Carbon {
                $targetDay = max(1, min(28, (int) ($setting->day_of_month ?? 1)));
                $slot = $now->copy()->day(min($targetDay, $now->daysInMonth))->setTime($hour, $minute, 0);
                if ($slot->gt($now)) {
                    $prev = $now->copy()->subMonthNoOverflow();
                    $slot = $prev->day(min($targetDay, $prev->daysInMonth))->setTime($hour, $minute, 0);
                }
                return $slot;
            })(),
            default => (function () use ($now, $hour, $minute): Carbon {
                $slot = $now->copy()->setTime($hour, $minute, 0);
                if ($slot->gt($now)) {
                    $slot->subDay();
                }
                return $slot;
            })(),
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function parseTime(?string $time): array
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', (string) $time, $matches)) {
            return [
                max(0, min(23, (int) $matches[1])),
                max(0, min(59, (int) $matches[2])),
            ];
        }

        return [2, 0];
    }

    protected function runPgDump(array $connection, string $outputPath): void
    {
        $args = array_merge(
            ['pg_dump'],
            $this->buildPgConnectionArgs($connection),
            [
                '--format=custom',
                '--compress=6',
                '--no-owner',
                '--no-privileges',
                '--file=' . $outputPath,
                (string) ($connection['database'] ?? 'postgres'),
            ]
        );

        $this->executePgProcess($args, $connection, 'فشل إنشاء النسخة الاحتياطية via pg_dump');
    }

    protected function runPgRestore(array $connection, string $inputPath): void
    {
        $args = array_merge(
            ['pg_restore'],
            $this->buildPgConnectionArgs($connection),
            [
                '--clean',
                '--if-exists',
                '--no-owner',
                '--no-privileges',
                '--single-transaction',
                '--exit-on-error',
                '--dbname=' . (string) ($connection['database'] ?? 'postgres'),
                $inputPath,
            ]
        );

        $this->executePgProcess($args, $connection, 'فشل استعادة النسخة الاحتياطية via pg_restore');
    }

    protected function runPsqlFile(array $connection, string $sqlPath): void
    {
        $args = array_merge(
            ['psql'],
            $this->buildPgConnectionArgs($connection),
            [
                '--set=ON_ERROR_STOP=1',
                '--single-transaction',
                '--dbname=' . (string) ($connection['database'] ?? 'postgres'),
                '--file=' . $sqlPath,
            ]
        );

        $this->executePgProcess($args, $connection, 'فشل تنفيذ ملف SQL أثناء الاستعادة');
    }

    /**
     * @return array<int, string>
     */
    protected function buildPgConnectionArgs(array $connection): array
    {
        return [
            '--host=' . (string) ($connection['host'] ?? '127.0.0.1'),
            '--port=' . (string) ($connection['port'] ?? '5432'),
            '--username=' . (string) ($connection['username'] ?? 'postgres'),
            '--no-password',
        ];
    }

    protected function executePgProcess(array $command, array $connection, string $errorPrefix): void
    {
        $process = new Process($command, null, [
            'PGPASSWORD' => (string) ($connection['password'] ?? ''),
        ]);
        $process->setTimeout(600);
        $process->run();

        if (! $process->isSuccessful()) {
            $detail = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("{$errorPrefix}: {$detail}");
        }
    }

    protected function decompressGzip(string $sourcePath, string $destPath): void
    {
        $src = gzopen($sourcePath, 'rb');
        if ($src === false) {
            throw new RuntimeException('فشل فتح الملف المضغوط (.sql.gz).');
        }

        $dst = fopen($destPath, 'wb');
        if ($dst === false) {
            gzclose($src);
            throw new RuntimeException('فشل إنشاء الملف المؤقت للاستعادة.');
        }

        try {
            while (! gzeof($src)) {
                $chunk = gzread($src, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('فشل قراءة بيانات الملف المضغوط.');
                }
                fwrite($dst, $chunk);
            }
        } finally {
            gzclose($src);
            fclose($dst);
        }
    }

    protected function isAllowedBackupFile(string $file): bool
    {
        $lower = strtolower($file);
        foreach (self::ALLOWED_EXTENSIONS as $ext) {
            if (str_ends_with($lower, $ext)) {
                return true;
            }
        }

        return false;
    }

    protected function detectExtension(string $filename): string
    {
        $lower = strtolower($filename);
        foreach (self::ALLOWED_EXTENSIONS as $ext) {
            if (str_ends_with($lower, $ext)) {
                return $ext;
            }
        }

        return '';
    }

    protected function detectBackupTriggerLabel(string $filename): string
    {
        if (str_contains($filename, '_auto.')) {
            return 'تلقائي';
        }
        if (str_contains($filename, '_pre_restore.')) {
            return 'أمان قبل الاستعادة';
        }
        if (str_contains($filename, '_manual.')) {
            return 'يدوي';
        }

        return 'أرشيفي';
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }

        return number_format($bytes / 1024, 2) . ' KB';
    }
}
