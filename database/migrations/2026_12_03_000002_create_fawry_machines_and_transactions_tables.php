<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fawry_machines', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 64)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('fawry_machines')->insert([
            [
                'name' => 'ماكينة فوري - الريسبشن',
                'code' => 'reception',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'ماكينة فوري - البار',
                'code' => 'bar',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::create('fawry_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fawry_machine_id')->constrained('fawry_machines')->cascadeOnDelete();
            $table->date('transaction_date');
            $table->string('type', 32); // collection, cashout_to_main, cashout_withdraw, main_topup, machine_expense, transfer_out, transfer_in
            $table->string('wallet_type', 16); // cashout, main
            $table->string('direction', 8); // in, out
            $table->decimal('amount', 12, 2);
            $table->string('funding_source', 24)->nullable(); // cash, instapay, wallet, external, cashout, machine
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['fawry_machine_id', 'wallet_type']);
            $table->index('transaction_date');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('fawry_machine_id')->nullable()->constrained('fawry_machines')->nullOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS capital_expenses_category_check');
            DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_category_check');
            DB::statement('ALTER TABLE expenses ALTER COLUMN category TYPE varchar(255)');
            DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_category_check CHECK (category IN ('construction','equipment','maintenance','renovation','utilities','electricity','worker_wages','employee_advance','salary','operational','other'))");

            DB::statement('ALTER TABLE safe_transactions DROP CONSTRAINT IF EXISTS safe_transactions_type_check');
            DB::statement('ALTER TABLE safe_transactions ALTER COLUMN type TYPE varchar(255)');
            DB::statement("ALTER TABLE safe_transactions ADD CONSTRAINT safe_transactions_type_check CHECK (type IN ('daily_deposit','bar_deposit','owner_withdrawal','owner_deposit','expense','debt_payment','fawry_topup','fawry_withdraw'))");
        } else {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('category')->change();
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->enum('category', [
                    'construction', 'equipment', 'maintenance', 'renovation', 'utilities',
                    'electricity', 'worker_wages', 'employee_advance', 'salary', 'operational', 'other',
                ])->change();
            });

            Schema::table('safe_transactions', function (Blueprint $table) {
                $table->string('type')->change();
            });
            Schema::table('safe_transactions', function (Blueprint $table) {
                $table->enum('type', [
                    'daily_deposit', 'bar_deposit', 'owner_withdrawal', 'owner_deposit',
                    'expense', 'debt_payment', 'fawry_topup', 'fawry_withdraw',
                ])->change();
            });
        }

        // Backfill existing daily & bar envelope Fawry collections into each machine's Cash Out wallet
        $receptionId = DB::table('fawry_machines')->where('code', 'reception')->value('id');
        $barId = DB::table('fawry_machines')->where('code', 'bar')->value('id');

        if ($receptionId) {
            $dailyEnvelopes = DB::table('daily_envelopes')->where('network_fawry_total', '>', 0)->get();
            foreach ($dailyEnvelopes as $env) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $env->envelope_date,
                    'type' => 'collection',
                    'wallet_type' => 'cashout',
                    'direction' => 'in',
                    'amount' => $env->network_fawry_total,
                    'reference_type' => 'App\\Models\\DailyEnvelope',
                    'reference_id' => $env->id,
                    'notes' => "تحصيل فوري ظرف الريسبشن ({$env->envelope_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if ($barId) {
            $barEnvelopes = DB::table('bar_envelopes')->where('network_fawry_total', '>', 0)->get();
            foreach ($barEnvelopes as $env) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $barId,
                    'transaction_date' => $env->bar_date,
                    'type' => 'collection',
                    'wallet_type' => 'cashout',
                    'direction' => 'in',
                    'amount' => $env->network_fawry_total,
                    'reference_type' => 'App\\Models\\BarEnvelope',
                    'reference_id' => $env->id,
                    'notes' => "تحصيل فوري ظرف البار ({$env->bar_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fawry_machine_id');
        });

        Schema::dropIfExists('fawry_transactions');
        Schema::dropIfExists('fawry_machines');
    }
};
