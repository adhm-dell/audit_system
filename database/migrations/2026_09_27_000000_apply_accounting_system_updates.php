<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Create employees table first
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('role', ['staff', 'trainer', 'reception', 'cleaner', 'worker', 'other']);
            $table->decimal('monthly_salary', 12, 2)->nullable();
            $table->string('phone')->nullable();
            $table->date('hire_date');
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // 2. Rename capital_expenses to expenses and add columns
        Schema::rename('capital_expenses', 'expenses');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS capital_expenses_category_check');
            DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_category_check');
            DB::statement('ALTER TABLE expenses ALTER COLUMN category TYPE varchar(255)');
            DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_category_check CHECK (category IN ('construction','equipment','maintenance','renovation','utilities','worker_wages','employee_advance','salary','operational','other'))");

            Schema::table('expenses', function (Blueprint $table) {
                $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->enum('digital_channel', ['instapay', 'wallet', 'fawry'])->nullable();
            });
        } else {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('category')->change();
            });
            Schema::table('expenses', function (Blueprint $table) {
                $table->enum('category', [
                    'construction','equipment','maintenance','renovation','utilities',
                    'worker_wages','employee_advance','salary','operational','other'
                ])->change();
                
                $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->enum('digital_channel', ['instapay', 'wallet', 'fawry'])->nullable();
            });
        }

        // 3. Add digital_channel and network breakdown to daily_envelopes
        Schema::table('daily_envelopes', function (Blueprint $table) {
            $table->enum('digital_channel', ['instapay', 'wallet', 'fawry'])->nullable();
            $table->decimal('network_instapay_total', 12, 2)->default(0)->after('cash_total');
            $table->decimal('network_wallet_total', 12, 2)->default(0)->after('network_instapay_total');
            $table->decimal('network_fawry_total', 12, 2)->default(0)->after('network_wallet_total');
        });

        // 4. Add digital_channel to owner_withdrawals
        Schema::table('owner_withdrawals', function (Blueprint $table) {
            $table->enum('digital_channel', ['instapay', 'wallet', 'fawry'])->nullable();
        });

        // 5. Add digital_channel to debt_payments
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->enum('digital_channel', ['instapay', 'wallet', 'fawry'])->nullable();
        });

        // 6. Create daily_envelope_items table
        Schema::create('daily_envelope_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_envelope_id')->constrained('daily_envelopes')->cascadeOnDelete();
            $table->enum('category', ['worker_wages', 'employee_advance', 'utilities', 'operational', 'other']);
            $table->decimal('amount', 12, 2);
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('paid_to')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // 7. Create bar_envelopes table
        Schema::create('bar_envelopes', function (Blueprint $table) {
            $table->id();
            $table->date('bar_date')->unique();
            $table->decimal('cash_total', 12, 2)->default(0);
            $table->decimal('network_instapay_total', 12, 2)->default(0);
            $table->decimal('network_wallet_total', 12, 2)->default(0);
            $table->decimal('network_fawry_total', 12, 2)->default(0);
            $table->decimal('network_total', 12, 2)->default(0);
            $table->decimal('debts_total', 12, 2)->default(0);
            $table->foreignId('debt_id')->nullable()->constrained('debts')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // 8. Update safe_transactions type enum
        DB::table('safe_transactions')->where('type', 'capital_expense')->update(['type' => 'expense']);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE safe_transactions DROP CONSTRAINT IF EXISTS safe_transactions_type_check');
            DB::statement('ALTER TABLE safe_transactions ALTER COLUMN type TYPE varchar(255)');
            DB::statement("ALTER TABLE safe_transactions ADD CONSTRAINT safe_transactions_type_check CHECK (type IN ('daily_deposit', 'bar_deposit', 'owner_withdrawal', 'expense', 'debt_payment'))");
        } else {
            Schema::table('safe_transactions', function (Blueprint $table) {
                $table->string('type')->change();
            });
            Schema::table('safe_transactions', function (Blueprint $table) {
                $table->enum('type', ['daily_deposit', 'bar_deposit', 'owner_withdrawal', 'expense', 'debt_payment'])->change();
            });
        }
    }

    public function down(): void
    {
        // Not implementing down for this complex transition as requested (non-destructive)
        // But for safe rollback we would reverse the operations.
    }
};
