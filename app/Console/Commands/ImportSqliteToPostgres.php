<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

class ImportSqliteToPostgres extends Command
{
    protected $signature = 'db:import-sqlite {--path=database/database.sqlite : Path to the source SQLite database file} {--fresh : Truncate destination tables before importing}';

    protected $description = 'Import data from an existing SQLite database into the active PostgreSQL database';

    /**
     * Tables ordered by foreign key dependencies.
     *
     * @var array<int, string>
     */
    protected array $orderedTables = [
        'users',
        'owners',
        'employees',
        'daily_envelopes',
        'daily_envelope_items',
        'owner_withdrawals',
        'owner_deposits',
        'expenses',
        'debts',
        'bar_envelopes',
        'fawry_machines',
        'fawry_transactions',
        'debt_installments',
        'debt_payments',
        'employee_transactions',
        'safe_transactions',
        'notification_settings',
        'notifications',
        'backup_settings',
    ];

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('Active database connection must be PostgreSQL (pgsql).');
            return self::FAILURE;
        }

        $pathOption = (string) $this->option('path');
        $sqlitePath = str_starts_with($pathOption, '/') ? $pathOption : base_path($pathOption);

        if (! file_exists($sqlitePath)) {
            $this->error("SQLite file not found: {$sqlitePath}");
            return self::FAILURE;
        }

        $sqlite = new PDO('sqlite:' . $sqlitePath);
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $existingSqliteTables = $sqlite
            ->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
            ->fetchAll(PDO::FETCH_COLUMN);

        try {
            DB::beginTransaction();

            if ($this->option('fresh')) {
                foreach (array_reverse($this->orderedTables) as $table) {
                    if (DB::getSchemaBuilder()->hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }
            }

            foreach ($this->orderedTables as $table) {
                if (! in_array($table, $existingSqliteTables, true)) {
                    continue;
                }
                if (! DB::getSchemaBuilder()->hasTable($table)) {
                    continue;
                }

                $rows = $sqlite->query("SELECT * FROM \"{$table}\"")->fetchAll(PDO::FETCH_ASSOC);
                if (empty($rows)) {
                    continue;
                }

                if (! $this->option('fresh') && DB::table($table)->exists()) {
                    $this->warn("Skipping {$table}: destination already has records (pass --fresh to overwrite).");
                    continue;
                }

                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insert($chunk);
                }

                $this->resetPgSequence($table);
                $this->info("Imported " . count($rows) . " row(s) into {$table}.");
            }

            DB::commit();
            $this->info('SQLite to PostgreSQL import completed.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Import failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function resetPgSequence(string $table): void
    {
        $seq = DB::selectOne("SELECT pg_get_serial_sequence(?, 'id') AS seq", [$table]);
        if ($seq && $seq->seq) {
            DB::statement(
                "SELECT setval(?, COALESCE((SELECT MAX(id) FROM \"{$table}\"), 1), (SELECT COUNT(*) > 0 FROM \"{$table}\"))",
                [$seq->seq]
            );
        }
    }
}
