<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_envelopes', function (Blueprint $table) {
            $table->decimal('shortage_amount', 12, 2)->default(0);
            $table->string('shortage_source', 16)->nullable();
            $table->foreignId('shortage_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->decimal('surplus_amount', 12, 2)->default(0);
            $table->string('surplus_source', 16)->nullable();
        });

        Schema::table('bar_envelopes', function (Blueprint $table) {
            $table->decimal('shortage_amount', 12, 2)->default(0);
            $table->string('shortage_source', 16)->nullable();
            $table->foreignId('shortage_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->decimal('surplus_amount', 12, 2)->default(0);
            $table->string('surplus_source', 16)->nullable();
            $table->decimal('net_cash_to_safe', 12, 2)->default(0);
            $table->decimal('net_digital', 12, 2)->default(0);
        });

        // Backfill existing bar_envelopes net columns
        DB::table('bar_envelopes')->update([
            'net_cash_to_safe' => DB::raw('cash_total'),
            'net_digital' => DB::raw('network_total'),
        ]);

        Schema::table('employee_transactions', function (Blueprint $table) {
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::table('employee_transactions', function (Blueprint $table) {
            $table->dropIndex(['reference_type', 'reference_id']);
            $table->dropColumn(['reference_type', 'reference_id']);
        });

        Schema::table('bar_envelopes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shortage_employee_id');
            $table->dropColumn([
                'shortage_amount',
                'shortage_source',
                'surplus_amount',
                'surplus_source',
                'net_cash_to_safe',
                'net_digital',
            ]);
        });

        Schema::table('daily_envelopes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shortage_employee_id');
            $table->dropColumn([
                'shortage_amount',
                'shortage_source',
                'surplus_amount',
                'surplus_source',
            ]);
        });
    }
};
