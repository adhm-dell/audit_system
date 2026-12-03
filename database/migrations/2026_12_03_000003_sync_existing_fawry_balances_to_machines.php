<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_deposits', function (Blueprint $table) {
            $table->foreignId('fawry_machine_id')->nullable()->constrained('fawry_machines')->nullOnDelete();
            $table->string('fawry_wallet_type', 16)->nullable();
        });

        $now = now();
        $receptionId = DB::table('fawry_machines')->where('code', 'reception')->value('id');
        if (! $receptionId) {
            return;
        }

        // 1. Backfill existing OwnerDeposits with fawry_amount > 0 into Reception Main Balance
        $deposits = DB::table('owner_deposits')->where('fawry_amount', '>', 0)->get();
        foreach ($deposits as $deposit) {
            DB::table('owner_deposits')
                ->where('id', $deposit->id)
                ->update([
                    'fawry_machine_id' => $receptionId,
                    'fawry_wallet_type' => 'main',
                ]);

            $exists = DB::table('fawry_transactions')
                ->where('reference_type', 'App\\Models\\OwnerDeposit')
                ->where('reference_id', $deposit->id)
                ->exists();

            if (! $exists) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $deposit->deposit_date,
                    'type' => 'owner_deposit',
                    'wallet_type' => 'main',
                    'direction' => 'in',
                    'amount' => $deposit->fawry_amount,
                    'funding_source' => 'external',
                    'reference_type' => 'App\\Models\\OwnerDeposit',
                    'reference_id' => $deposit->id,
                    'notes' => "إيداع / رصيد ابتدائي فوري ({$deposit->deposit_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 2. Backfill existing Expenses with fawry_amount > 0 that weren't attached to a machine
        $expenses = DB::table('expenses')
            ->where('fawry_amount', '>', 0)
            ->whereNull('fawry_machine_id')
            ->get();

        foreach ($expenses as $expense) {
            DB::table('expenses')
                ->where('id', $expense->id)
                ->update(['fawry_machine_id' => $receptionId]);

            $exists = DB::table('fawry_transactions')
                ->where('reference_type', 'App\\Models\\Expense')
                ->where('reference_id', $expense->id)
                ->exists();

            if (! $exists) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $expense->expense_date,
                    'type' => 'machine_expense',
                    'wallet_type' => 'main',
                    'direction' => 'out',
                    'amount' => $expense->fawry_amount,
                    'reference_type' => 'App\\Models\\Expense',
                    'reference_id' => $expense->id,
                    'notes' => $expense->title,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 3. Backfill existing OwnerWithdrawals with fawry_amount > 0
        $withdrawals = DB::table('owner_withdrawals')->where('fawry_amount', '>', 0)->get();
        foreach ($withdrawals as $withdrawal) {
            $exists = DB::table('fawry_transactions')
                ->where('reference_type', 'App\\Models\\OwnerWithdrawal')
                ->where('reference_id', $withdrawal->id)
                ->exists();

            if (! $exists) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $withdrawal->withdrawal_date,
                    'type' => 'owner_withdrawal',
                    'wallet_type' => 'cashout',
                    'direction' => 'out',
                    'amount' => $withdrawal->fawry_amount,
                    'reference_type' => 'App\\Models\\OwnerWithdrawal',
                    'reference_id' => $withdrawal->id,
                    'notes' => "مسحوبات شريك من فوري ({$withdrawal->withdrawal_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 4. Backfill existing DebtPayments with fawry_amount > 0
        $debtPayments = DB::table('debt_payments')
            ->join('debts', 'debts.id', '=', 'debt_payments.debt_id')
            ->where('debt_payments.fawry_amount', '>', 0)
            ->select('debt_payments.*', 'debts.direction as debt_direction')
            ->get();

        foreach ($debtPayments as $payment) {
            $exists = DB::table('fawry_transactions')
                ->where('reference_type', 'App\\Models\\DebtPayment')
                ->where('reference_id', $payment->id)
                ->exists();

            if (! $exists) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $payment->payment_date,
                    'type' => 'debt_payment',
                    'wallet_type' => 'cashout',
                    'direction' => $payment->debt_direction === 'receivable' ? 'in' : 'out',
                    'amount' => $payment->fawry_amount,
                    'reference_type' => 'App\\Models\\DebtPayment',
                    'reference_id' => $payment->id,
                    'notes' => "دفعة مديونية فوري ({$payment->payment_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 5. Backfill DailyEnvelopes whose expenses were paid from Fawry directly
        $fawryExpenseEnvelopes = DB::table('daily_envelopes')
            ->where('expenses_already_deducted', false)
            ->where('expenses_paid_from', 'digital')
            ->where('digital_channel', 'fawry')
            ->where('expenses_total', '>', 0)
            ->get();

        foreach ($fawryExpenseEnvelopes as $env) {
            $exists = DB::table('fawry_transactions')
                ->where('reference_type', 'App\\Models\\DailyEnvelope')
                ->where('reference_id', $env->id)
                ->where('type', 'envelope_expense')
                ->exists();

            if (! $exists) {
                DB::table('fawry_transactions')->insert([
                    'fawry_machine_id' => $receptionId,
                    'transaction_date' => $env->envelope_date,
                    'type' => 'envelope_expense',
                    'wallet_type' => 'main',
                    'direction' => 'out',
                    'amount' => $env->expenses_total,
                    'reference_type' => 'App\\Models\\DailyEnvelope',
                    'reference_id' => $env->id,
                    'notes' => "مصاريف ظرف الريسبشن من فوري ({$env->envelope_date})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('owner_deposits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fawry_machine_id');
            $table->dropColumn('fawry_wallet_type');
        });
    }
};
