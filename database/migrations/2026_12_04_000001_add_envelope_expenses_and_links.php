<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bar_envelopes', function (Blueprint $table) {
            $table->decimal('expenses_total', 12, 2)->default(0)->after('network_total');
            $table->string('expenses_paid_from', 16)->default('cash')->after('expenses_total');
            $table->string('digital_channel', 16)->nullable()->after('expenses_paid_from');
            $table->boolean('expenses_already_deducted')->default(false)->after('digital_channel');
        });

        Schema::create('bar_envelope_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bar_envelope_id')->constrained('bar_envelopes')->cascadeOnDelete();
            $table->string('category');
            $table->decimal('amount', 12, 2);
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('paid_to')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('reference_type')->nullable()->after('notes');
            $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
            $table->index(['reference_type', 'reference_id']);
        });

        // Backfill existing DailyEnvelopeItem rows into expenses so they appear in المصاريف
        $now = now();
        $receptionMachineId = DB::table('fawry_machines')->where('code', 'reception')->value('id');
        $categoryLabels = [
            'worker_wages' => 'أجور عمال',
            'employee_advance' => 'سلفة موظف',
            'utilities' => 'مرافق',
            'operational' => 'مصروفات تشغيل',
            'other' => 'أخرى',
        ];

        $items = DB::table('daily_envelope_items')
            ->join('daily_envelopes', 'daily_envelopes.id', '=', 'daily_envelope_items.daily_envelope_id')
            ->select(
                'daily_envelope_items.*',
                'daily_envelopes.envelope_date',
                'daily_envelopes.expenses_already_deducted',
                'daily_envelopes.expenses_paid_from',
                'daily_envelopes.digital_channel',
            )
            ->get();

        foreach ($items as $item) {
            $exists = DB::table('expenses')
                ->where('reference_type', 'App\\Models\\DailyEnvelopeItem')
                ->where('reference_id', $item->id)
                ->exists();

            if ($exists) {
                continue;
            }

            $amount = (float) $item->amount;
            $cash = 0;
            $instapay = 0;
            $wallet = 0;
            $fawry = 0;
            $fawryMachineId = null;

            if ($item->expenses_already_deducted || $item->expenses_paid_from === 'cash') {
                $cash = $amount;
            } elseif ($item->digital_channel === 'instapay') {
                $instapay = $amount;
            } elseif ($item->digital_channel === 'wallet') {
                $wallet = $amount;
            } elseif ($item->digital_channel === 'fawry') {
                $fawry = $amount;
                $fawryMachineId = $receptionMachineId;
            } else {
                $cash = $amount;
            }

            $catLabel = $categoryLabels[$item->category] ?? $item->category;
            $title = $item->paid_to
                ? "{$catLabel} - {$item->paid_to} (ظرف الريسبشن)"
                : "{$catLabel} (ظرف الريسبشن)";

            DB::table('expenses')->insert([
                'expense_date' => $item->envelope_date,
                'title' => $title,
                'category' => $item->category,
                'amount' => $amount,
                'cash_amount' => $cash,
                'instapay_amount' => $instapay,
                'wallet_amount' => $wallet,
                'fawry_amount' => $fawry,
                'fawry_machine_id' => $fawryMachineId,
                'employee_id' => $item->employee_id,
                'paid_to' => $item->paid_to,
                'notes' => $item->notes,
                'reference_type' => 'App\\Models\\DailyEnvelopeItem',
                'reference_id' => $item->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('expenses')
            ->whereIn('reference_type', [
                'App\\Models\\DailyEnvelopeItem',
                'App\\Models\\BarEnvelopeItem',
            ])
            ->delete();

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['reference_type', 'reference_id']);
            $table->dropColumn(['reference_type', 'reference_id']);
        });

        Schema::dropIfExists('bar_envelope_items');

        Schema::table('bar_envelopes', function (Blueprint $table) {
            $table->dropColumn([
                'expenses_total',
                'expenses_paid_from',
                'digital_channel',
                'expenses_already_deducted',
            ]);
        });
    }
};
