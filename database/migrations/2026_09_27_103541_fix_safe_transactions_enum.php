<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE safe_transactions DROP CONSTRAINT IF EXISTS safe_transactions_type_check');
            DB::statement('ALTER TABLE safe_transactions ALTER COLUMN type TYPE varchar(255)');
            DB::statement("ALTER TABLE safe_transactions ADD CONSTRAINT safe_transactions_type_check CHECK (type IN ('daily_deposit', 'bar_deposit', 'owner_withdrawal', 'owner_deposit', 'expense', 'debt_payment'))");
            return;
        }

        Schema::table('safe_transactions', function (Blueprint $table) {
            $table->string('type')->change();
        });

        Schema::table('safe_transactions', function (Blueprint $table) {
            $table->enum('type', [
                'daily_deposit', 
                'bar_deposit', 
                'owner_withdrawal', 
                'owner_deposit',
                'expense', 
                'debt_payment'
            ])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 
    }
};
