<?php

namespace App\Services;

use App\Models\BarEnvelope;
use App\Models\DailyEnvelope;
use App\Models\DebtPayment;
use App\Models\Expense;
use App\Models\FawryTransaction;
use App\Models\OwnerDeposit;
use App\Models\OwnerWithdrawal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SafeBalanceService
{
    /**
     * Get current cash balance.
     */
    public function getCashBalance(): float
    {
        $deposits = DailyEnvelope::sum('net_cash_to_safe');
        $barDeposits = BarEnvelope::sum('net_cash_to_safe');

        $ownerDeposits = OwnerDeposit::sum('cash_amount');
        $fawryWithdrawalsIn = FawryTransaction::where('type', 'cashout_withdraw')
            ->where('funding_source', 'cash')
            ->sum('amount');

        $fawryTopupsOut = FawryTransaction::where('type', 'main_topup')
            ->where('funding_source', 'cash')
            ->sum('amount');

        $withdrawals = OwnerWithdrawal::sum('cash_amount');
        $expenses = Expense::whereNull('reference_type')->sum('cash_amount');

        $debtPaymentsOut = DebtPayment::whereHas('debt', fn ($q) => $q->where('direction', 'payable'))
            ->sum('cash_amount');

        $debtPaymentsIn = DebtPayment::whereHas('debt', fn ($q) => $q->where('direction', 'receivable'))
            ->sum('cash_amount');

        return $deposits + $barDeposits + $ownerDeposits + $fawryWithdrawalsIn
            - $fawryTopupsOut - $withdrawals - $expenses - $debtPaymentsOut + $debtPaymentsIn;
    }

    /**
     * Get digital balance for a specific channel.
     */
    public function getDigitalChannelBalance(string $channel): float
    {
        $deposits = DailyEnvelope::sum("network_{$channel}_total");
        $barDeposits = BarEnvelope::sum("network_{$channel}_total");

        $ownerDeposits = OwnerDeposit::sum("{$channel}_amount");

        $envelopeExpenses = DailyEnvelope::where('expenses_already_deducted', false)
            ->where('expenses_paid_from', 'digital')
            ->where('digital_channel', $channel)
            ->sum('expenses_total')
            + BarEnvelope::where('expenses_already_deducted', false)
                ->where('expenses_paid_from', 'digital')
                ->where('digital_channel', $channel)
                ->sum('expenses_total');

        $withdrawals = OwnerWithdrawal::sum("{$channel}_amount");
        $expenses = Expense::whereNull('reference_type')->sum("{$channel}_amount");

        $debtPaymentsOut = DebtPayment::whereHas('debt', fn ($q) => $q->where('direction', 'payable'))
            ->sum("{$channel}_amount");

        $debtPaymentsIn = DebtPayment::whereHas('debt', fn ($q) => $q->where('direction', 'receivable'))
            ->sum("{$channel}_amount");

        $fawryChannelAdjustment = 0.0;
        if ($channel === 'fawry') {
            $topupsIn = FawryTransaction::where('type', 'main_topup')
                ->where('direction', 'in')
                ->sum('amount');
            $withdrawalsOut = FawryTransaction::where('type', 'cashout_withdraw')
                ->where('direction', 'out')
                ->sum('amount');
            $fawryChannelAdjustment = (float) ($topupsIn - $withdrawalsOut);
        } elseif (in_array($channel, ['instapay', 'wallet'], true)) {
            $withdrawalsIn = FawryTransaction::where('type', 'cashout_withdraw')
                ->where('funding_source', $channel)
                ->sum('amount');
            $topupsOut = FawryTransaction::where('type', 'main_topup')
                ->where('funding_source', $channel)
                ->sum('amount');
            $fawryChannelAdjustment = (float) ($withdrawalsIn - $topupsOut);
        }

        return $deposits + $barDeposits + $ownerDeposits + $fawryChannelAdjustment
            - $envelopeExpenses - $withdrawals - $expenses - $debtPaymentsOut + $debtPaymentsIn;
    }

    public function getInstapayBalance(): float { return $this->getDigitalChannelBalance('instapay'); }
    public function getWalletBalance(): float { return $this->getDigitalChannelBalance('wallet'); }
    public function getFawryBalance(): float { return $this->getDigitalChannelBalance('fawry'); }

    /**
     * Get net digital adjustments not tied to a specific digital channel
     * (general network shortages/surpluses and unallocated digital envelope expenses).
     */
    public function getUnallocatedDigitalAdjustment(): float
    {
        $shortages = DailyEnvelope::where('shortage_source', 'digital')->sum('shortage_amount')
            + BarEnvelope::where('shortage_source', 'digital')->sum('shortage_amount');

        $surpluses = DailyEnvelope::where('surplus_source', 'digital')->sum('surplus_amount')
            + BarEnvelope::where('surplus_source', 'digital')->sum('surplus_amount');

        $unallocatedExpenses = DailyEnvelope::where('expenses_already_deducted', false)
            ->where('expenses_paid_from', 'digital')
            ->whereNull('digital_channel')
            ->sum('expenses_total')
            + BarEnvelope::where('expenses_already_deducted', false)
                ->where('expenses_paid_from', 'digital')
                ->whereNull('digital_channel')
                ->sum('expenses_total');

        return (float) ($surpluses - $shortages - $unallocatedExpenses);
    }

    /**
     * Get current total digital/network balance.
     */
    public function getDigitalBalance(): float
    {
        return $this->getInstapayBalance()
            + $this->getWalletBalance()
            + $this->getFawryBalance()
            + $this->getUnallocatedDigitalAdjustment();
    }

    /**
     * Get both balances as a snapshot array.
     */
    public function getBalanceSnapshot(): array
    {
        return [
            'cash' => $this->getCashBalance(),
            'digital' => $this->getDigitalBalance(),
        ];
    }

    /**
     * Get balance as of a specific date for a given source.
     */
    public function getBalanceAsOf(Carbon $date, string $source = 'cash'): float
    {
        $column = $source === 'cash' ? 'net_cash_to_safe' : 'net_digital';

        $deposits = DailyEnvelope::where('envelope_date', '<=', $date)->sum($column);
        $barDeposits = BarEnvelope::where('bar_date', '<=', $date)->sum($source === 'cash' ? 'net_cash_to_safe' : 'net_digital');

        if ($source === 'cash') {
            $ownerDeposits = OwnerDeposit::where('deposit_date', '<=', $date)->sum('cash_amount');
            $fawryIn = FawryTransaction::where('transaction_date', '<=', $date)
                ->where('type', 'cashout_withdraw')
                ->where('funding_source', 'cash')
                ->sum('amount');
            $fawryOut = FawryTransaction::where('transaction_date', '<=', $date)
                ->where('type', 'main_topup')
                ->where('funding_source', 'cash')
                ->sum('amount');
            $withdrawals = OwnerWithdrawal::where('withdrawal_date', '<=', $date)->sum('cash_amount');
            $expenses = Expense::whereNull('reference_type')->where('expense_date', '<=', $date)->sum('cash_amount');
            $debtPaymentsOut = DebtPayment::where('payment_date', '<=', $date)
                ->whereHas('debt', fn ($q) => $q->where('direction', 'payable'))->sum('cash_amount');
            $debtPaymentsIn = DebtPayment::where('payment_date', '<=', $date)
                ->whereHas('debt', fn ($q) => $q->where('direction', 'receivable'))->sum('cash_amount');

            return $deposits + $barDeposits + $ownerDeposits + $fawryIn - $fawryOut
                - $withdrawals - $expenses - $debtPaymentsOut + $debtPaymentsIn;
        }

        $ownerDeposits = OwnerDeposit::where('deposit_date', '<=', $date)
            ->sum(DB::raw('instapay_amount + wallet_amount + fawry_amount'));
        $fawryIn = FawryTransaction::where('transaction_date', '<=', $date)
            ->where('type', 'main_topup')
            ->whereIn('funding_source', ['cash', 'external'])
            ->sum('amount');
        $fawryOut = FawryTransaction::where('transaction_date', '<=', $date)
            ->where('type', 'cashout_withdraw')
            ->where('funding_source', 'cash')
            ->sum('amount');
        $withdrawals = OwnerWithdrawal::where('withdrawal_date', '<=', $date)
            ->sum(DB::raw('instapay_amount + wallet_amount + fawry_amount'));
        $expenses = Expense::whereNull('reference_type')
            ->where('expense_date', '<=', $date)
            ->sum(DB::raw('instapay_amount + wallet_amount + fawry_amount'));
        $debtPaymentsOut = DebtPayment::where('payment_date', '<=', $date)
            ->whereHas('debt', fn ($q) => $q->where('direction', 'payable'))
            ->sum(DB::raw('instapay_amount + wallet_amount + fawry_amount'));
        $debtPaymentsIn = DebtPayment::where('payment_date', '<=', $date)
            ->whereHas('debt', fn ($q) => $q->where('direction', 'receivable'))
            ->sum(DB::raw('instapay_amount + wallet_amount + fawry_amount'));

        return $deposits + $barDeposits + $ownerDeposits + $fawryIn - $fawryOut
            - $withdrawals - $expenses - $debtPaymentsOut + $debtPaymentsIn;
    }

    /**
     * Check if a withdrawal/expense amount would push the balance negative.
     */
    public function wouldGoNegative(string $source, float $amount, ?string $channel = null): bool
    {
        $currentBalance = $this->getBalance($source, $channel);

        return ($currentBalance - $amount) < 0;
    }

    /**
     * Get the current balance for a specific source and optional channel.
     */
    public function getBalance(string $source, ?string $channel = null): float
    {
        if ($source === 'cash') {
            return $this->getCashBalance();
        }

        if ($channel) {
            return $this->getDigitalChannelBalance($channel);
        }

        return $this->getDigitalBalance();
    }
}
