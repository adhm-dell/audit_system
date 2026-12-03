<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\FawryMachine;
use App\Models\FawryTransaction;
use App\Models\SafeTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FawryService
{
    public function __construct(
        protected SafeBalanceService $balanceService,
    ) {}

    public function getWalletBalance(int $machineId, string $walletType): float
    {
        $in = (float) FawryTransaction::where('fawry_machine_id', $machineId)
            ->where('wallet_type', $walletType)
            ->where('direction', 'in')
            ->sum('amount');

        $out = (float) FawryTransaction::where('fawry_machine_id', $machineId)
            ->where('wallet_type', $walletType)
            ->where('direction', 'out')
            ->sum('amount');

        return round($in - $out, 2);
    }

    public function transferCashoutToMain(
        int $fromMachineId,
        int $toMachineId,
        float $amount,
        Carbon|string $date,
        ?string $notes = null,
    ): void {
        if ($amount <= 0) {
            throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        $available = $this->getWalletBalance($fromMachineId, 'cashout');
        if ($amount > $available + 0.001) {
            throw new InvalidArgumentException('رصيد الكاش أوت غير كافٍ. المتاح: ' . number_format($available, 2) . ' ج.م');
        }

        $parsedDate = $date instanceof Carbon ? $date->toDateString() : (string) $date;
        $fromMachine = FawryMachine::findOrFail($fromMachineId);
        $toMachine = FawryMachine::findOrFail($toMachineId);
        $isSame = $fromMachineId === $toMachineId;
        $funding = $isSame ? 'cashout' : 'machine';
        $defaultNote = $isSame
            ? "تحويل من كاش أوت إلى الرصيد الرئيسي ({$fromMachine->name})"
            : "تحويل من كاش أوت ({$fromMachine->name}) إلى الرصيد الرئيسي ({$toMachine->name})";

        DB::transaction(function () use ($fromMachineId, $toMachineId, $amount, $parsedDate, $funding, $notes, $defaultNote): void {
            $outTx = FawryTransaction::create([
                'fawry_machine_id' => $fromMachineId,
                'transaction_date' => $parsedDate,
                'type' => 'cashout_to_main',
                'wallet_type' => 'cashout',
                'direction' => 'out',
                'amount' => $amount,
                'funding_source' => $funding,
                'notes' => $notes ?: $defaultNote,
            ]);

            $inTx = FawryTransaction::create([
                'fawry_machine_id' => $toMachineId,
                'transaction_date' => $parsedDate,
                'type' => 'cashout_to_main',
                'wallet_type' => 'main',
                'direction' => 'in',
                'amount' => $amount,
                'funding_source' => $funding,
                'reference_type' => FawryTransaction::class,
                'reference_id' => $outTx->id,
                'notes' => $notes ?: $defaultNote,
            ]);

            $outTx->update([
                'reference_type' => FawryTransaction::class,
                'reference_id' => $inTx->id,
            ]);
        });
    }

    public function transferMainBetweenMachines(
        int $fromMachineId,
        int $toMachineId,
        float $amount,
        Carbon|string $date,
        ?string $notes = null,
    ): void {
        if ($fromMachineId === $toMachineId) {
            throw new InvalidArgumentException('اختر ماكينة مختلفة للتحويل.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        $available = $this->getWalletBalance($fromMachineId, 'main');
        if ($amount > $available + 0.001) {
            throw new InvalidArgumentException('الرصيد الرئيسي غير كافٍ. المتاح: ' . number_format($available, 2) . ' ج.م');
        }

        $parsedDate = $date instanceof Carbon ? $date->toDateString() : (string) $date;
        $fromMachine = FawryMachine::findOrFail($fromMachineId);
        $toMachine = FawryMachine::findOrFail($toMachineId);
        $defaultNote = "تحويل رصيد رئيسي من {$fromMachine->name} إلى {$toMachine->name}";

        DB::transaction(function () use ($fromMachineId, $toMachineId, $amount, $parsedDate, $notes, $defaultNote): void {
            $outTx = FawryTransaction::create([
                'fawry_machine_id' => $fromMachineId,
                'transaction_date' => $parsedDate,
                'type' => 'transfer_out',
                'wallet_type' => 'main',
                'direction' => 'out',
                'amount' => $amount,
                'funding_source' => 'machine',
                'notes' => $notes ?: $defaultNote,
            ]);

            $inTx = FawryTransaction::create([
                'fawry_machine_id' => $toMachineId,
                'transaction_date' => $parsedDate,
                'type' => 'transfer_in',
                'wallet_type' => 'main',
                'direction' => 'in',
                'amount' => $amount,
                'funding_source' => 'machine',
                'reference_type' => FawryTransaction::class,
                'reference_id' => $outTx->id,
                'notes' => $notes ?: $defaultNote,
            ]);

            $outTx->update([
                'reference_type' => FawryTransaction::class,
                'reference_id' => $inTx->id,
            ]);
        });
    }

    public function topupMainBalance(
        int $machineId,
        float $amount,
        string $fundingSource,
        Carbon|string $date,
        ?string $notes = null,
    ): FawryTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        if (! in_array($fundingSource, ['cash', 'instapay', 'wallet', 'external'], true)) {
            throw new InvalidArgumentException('مصدر الشحن غير صالح.');
        }

        if ($fundingSource === 'cash') {
            $available = $this->balanceService->getCashBalance();
            if ($amount > $available + 0.001) {
                throw new InvalidArgumentException('الرصيد النقدي غير كافٍ. المتاح: ' . number_format($available, 2) . ' ج.م');
            }
        } elseif (in_array($fundingSource, ['instapay', 'wallet'], true)) {
            $available = $this->balanceService->getDigitalChannelBalance($fundingSource);
            if ($amount > $available + 0.001) {
                throw new InvalidArgumentException("رصيد {$fundingSource} غير كافٍ. المتاح: " . number_format($available, 2) . ' ج.م');
            }
        }

        $parsedDate = $date instanceof Carbon ? $date->toDateString() : (string) $date;
        $machine = FawryMachine::findOrFail($machineId);
        $sourceLabel = FawryTransaction::fundingSourceLabels()[$fundingSource] ?? $fundingSource;

        return DB::transaction(function () use ($machineId, $amount, $fundingSource, $parsedDate, $notes, $machine, $sourceLabel): FawryTransaction {
            $tx = FawryTransaction::create([
                'fawry_machine_id' => $machineId,
                'transaction_date' => $parsedDate,
                'type' => 'main_topup',
                'wallet_type' => 'main',
                'direction' => 'in',
                'amount' => $amount,
                'funding_source' => $fundingSource,
                'notes' => $notes ?: "شحن الرصيد الرئيسي ({$machine->name}) من {$sourceLabel}",
            ]);

            $snapshot = $this->balanceService->getBalanceSnapshot();

            if ($fundingSource !== 'external') {
                SafeTransaction::create([
                    'transaction_date' => $parsedDate,
                    'type' => 'fawry_topup',
                    'source' => $fundingSource === 'cash' ? 'cash' : 'digital',
                    'direction' => 'out',
                    'amount' => $amount,
                    'reference_type' => FawryTransaction::class,
                    'reference_id' => $tx->id,
                    'balance_after_cash' => $snapshot['cash'],
                    'balance_after_digital' => $snapshot['digital'],
                ]);
            }

            SafeTransaction::create([
                'transaction_date' => $parsedDate,
                'type' => 'fawry_topup',
                'source' => 'digital',
                'direction' => 'in',
                'amount' => $amount,
                'reference_type' => FawryTransaction::class,
                'reference_id' => $tx->id,
                'balance_after_cash' => $snapshot['cash'],
                'balance_after_digital' => $snapshot['digital'],
            ]);

            return $tx;
        });
    }

    public function withdrawCashoutToSafe(
        int $machineId,
        float $amount,
        string $destination,
        Carbon|string $date,
        ?string $notes = null,
    ): FawryTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        if (! in_array($destination, ['cash', 'instapay', 'wallet'], true)) {
            throw new InvalidArgumentException('جهة التحويل غير صالحة.');
        }

        $available = $this->getWalletBalance($machineId, 'cashout');
        if ($amount > $available + 0.001) {
            throw new InvalidArgumentException('رصيد الكاش أوت غير كافٍ. المتاح: ' . number_format($available, 2) . ' ج.م');
        }

        $parsedDate = $date instanceof Carbon ? $date->toDateString() : (string) $date;
        $machine = FawryMachine::findOrFail($machineId);
        $destLabel = FawryTransaction::fundingSourceLabels()[$destination] ?? $destination;

        return DB::transaction(function () use ($machineId, $amount, $destination, $parsedDate, $notes, $machine, $destLabel): FawryTransaction {
            $tx = FawryTransaction::create([
                'fawry_machine_id' => $machineId,
                'transaction_date' => $parsedDate,
                'type' => 'cashout_withdraw',
                'wallet_type' => 'cashout',
                'direction' => 'out',
                'amount' => $amount,
                'funding_source' => $destination,
                'notes' => $notes ?: "تصفية كاش أوت ({$machine->name}) إلى {$destLabel}",
            ]);

            $snapshot = $this->balanceService->getBalanceSnapshot();

            SafeTransaction::create([
                'transaction_date' => $parsedDate,
                'type' => 'fawry_withdraw',
                'source' => 'digital',
                'direction' => 'out',
                'amount' => $amount,
                'reference_type' => FawryTransaction::class,
                'reference_id' => $tx->id,
                'balance_after_cash' => $snapshot['cash'],
                'balance_after_digital' => $snapshot['digital'],
            ]);

            SafeTransaction::create([
                'transaction_date' => $parsedDate,
                'type' => 'fawry_withdraw',
                'source' => $destination === 'cash' ? 'cash' : 'digital',
                'direction' => 'in',
                'amount' => $amount,
                'reference_type' => FawryTransaction::class,
                'reference_id' => $tx->id,
                'balance_after_cash' => $snapshot['cash'],
                'balance_after_digital' => $snapshot['digital'],
            ]);

            return $tx;
        });
    }

    public function recordMachineExpense(
        int $machineId,
        string $category,
        string $title,
        float $amount,
        Carbon|string $date,
        ?string $attachmentPath = null,
        ?string $notes = null,
    ): Expense {
        if ($amount <= 0) {
            throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        $available = $this->getWalletBalance($machineId, 'main');
        if ($amount > $available + 0.001) {
            throw new InvalidArgumentException('الرصيد الرئيسي في الماكينة غير كافٍ. المتاح: ' . number_format($available, 2) . ' ج.م');
        }

        $parsedDate = $date instanceof Carbon ? $date->toDateString() : (string) $date;

        return Expense::create([
            'expense_date' => $parsedDate,
            'title' => $title,
            'category' => $category,
            'cash_amount' => 0,
            'instapay_amount' => 0,
            'wallet_amount' => 0,
            'fawry_amount' => $amount,
            'fawry_machine_id' => $machineId,
            'attachment_path' => $attachmentPath,
            'notes' => $notes,
        ]);
    }

    public function deleteManualTransaction(FawryTransaction $tx): void
    {
        if (in_array($tx->type, ['collection', 'machine_expense', 'owner_deposit', 'owner_withdrawal', 'debt_payment', 'envelope_expense'], true)) {
            throw new InvalidArgumentException('لا يمكن حذف حركة مرتبطة بسجل أصلي من هنا؛ عدّل أو احذف السجل الأصلي بدلاً من ذلك.');
        }

        DB::transaction(function () use ($tx): void {
            $tx->safeTransactions()->delete();

            if ($tx->reference_type === FawryTransaction::class && $tx->reference_id) {
                $paired = FawryTransaction::find($tx->reference_id);
                if ($paired) {
                    $paired->safeTransactions()->delete();
                    $paired->delete();
                }
            }

            $tx->delete();
        });
    }
}
