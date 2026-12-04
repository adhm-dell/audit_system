<?php

namespace App\Models\Concerns;

use App\Models\Employee;
use App\Models\EmployeeTransaction;
use App\Models\Expense;
use App\Models\FawryMachine;
use App\Models\FawryTransaction;
use App\Models\SafeTransaction;
use App\Services\SafeBalanceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasEnvelopeAdjustments
{
    public function shortageEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'shortage_employee_id');
    }

    public function safeTransactions(): MorphMany
    {
        return $this->morphMany(SafeTransaction::class, 'reference');
    }

    public function employeeTransactions(): MorphMany
    {
        return $this->morphMany(EmployeeTransaction::class, 'reference');
    }

    public function fawryTransactions(): MorphMany
    {
        return $this->morphMany(FawryTransaction::class, 'reference');
    }

    public function normalizeAdjustments(): void
    {
        $shortage = round((float) ($this->shortage_amount ?? 0), 2);
        if ($shortage <= 0) {
            $this->shortage_amount = 0;
            $this->shortage_source = null;
            $this->shortage_employee_id = null;
        } else {
            $this->shortage_amount = $shortage;
            $this->shortage_source = in_array($this->shortage_source, ['cash', 'digital'], true)
                ? $this->shortage_source
                : 'cash';
        }

        $surplus = round((float) ($this->surplus_amount ?? 0), 2);
        if ($surplus <= 0) {
            $this->surplus_amount = 0;
            $this->surplus_source = null;
        } else {
            $this->surplus_amount = $surplus;
            $this->surplus_source = in_array($this->surplus_source, ['cash', 'digital'], true)
                ? $this->surplus_source
                : 'cash';
        }
    }

    /**
     * Apply shortage (subtracted) and surplus (added) to cash/digital net amounts.
     *
     * @return array{0: float, 1: float}
     */
    protected function applyAdjustmentOffsets(float $cashNet, float $digitalNet): array
    {
        $shortage = (float) ($this->shortage_amount ?? 0);
        if ($shortage > 0) {
            if ($this->shortage_source === 'digital') {
                $digitalNet -= $shortage;
            } else {
                $cashNet -= $shortage;
            }
        }

        $surplus = (float) ($this->surplus_amount ?? 0);
        if ($surplus > 0) {
            if ($this->surplus_source === 'digital') {
                $digitalNet += $surplus;
            } else {
                $cashNet += $surplus;
            }
        }

        return [round($cashNet, 2), round($digitalNet, 2)];
    }

    public function syncShortageDeduction(Carbon|string $date, string $envelopeLabel): void
    {
        $shortage = (float) ($this->shortage_amount ?? 0);
        $employeeId = $this->shortage_employee_id;

        if ($shortage <= 0 || empty($employeeId)) {
            $this->employeeTransactions()->delete();
            return;
        }

        $parsedDate = $date instanceof Carbon ? $date : Carbon::parse($date);
        $sourceLabel = $this->shortage_source === 'digital' ? 'شبكة' : 'كاش';

        $this->employeeTransactions()->updateOrCreate(
            [
                'reference_type' => static::class,
                'reference_id' => $this->id,
            ],
            [
                'employee_id' => $employeeId,
                'type' => 'deduction',
                'amount' => $shortage,
                'transaction_date' => $parsedDate->toDateString(),
                'notes' => "عجز {$envelopeLabel} ({$parsedDate->format('Y-m-d')}) - {$sourceLabel}",
            ]
        );
    }

    public function syncSafeTransactions(SafeBalanceService $balanceService, Carbon|string $date, string $type): void
    {
        $this->safeTransactions()->delete();

        $snapshot = $balanceService->getBalanceSnapshot();

        $entries = [
            'cash' => (float) ($this->net_cash_to_safe ?? 0),
            'digital' => (float) ($this->net_digital ?? 0),
        ];

        foreach ($entries as $source => $netAmount) {
            if (abs($netAmount) < 0.01) {
                continue;
            }

            SafeTransaction::create([
                'transaction_date' => $date,
                'type' => $type,
                'source' => $source,
                'direction' => $netAmount >= 0 ? 'in' : 'out',
                'amount' => abs($netAmount),
                'reference_type' => static::class,
                'reference_id' => $this->id,
                'balance_after_cash' => $snapshot['cash'],
                'balance_after_digital' => $snapshot['digital'],
            ]);
        }
    }

    public function syncFawryCollection(
        Carbon|string $date,
        string $machineCode,
        string $defaultMachineName,
        string $envelopeLabel,
    ): void {
        $this->fawryTransactions()->delete();

        $parsedDate = $date instanceof Carbon ? $date : Carbon::parse($date);
        $fawryAmount = round((float) ($this->network_fawry_total ?? 0), 2);
        $envelopeExpenseAmount = (
            isset($this->expenses_already_deducted)
            && ! $this->expenses_already_deducted
            && ($this->expenses_paid_from ?? null) === 'digital'
            && ($this->digital_channel ?? null) === 'fawry'
        )
            ? round((float) ($this->expenses_total ?? 0), 2)
            : 0.0;

        if ($fawryAmount <= 0 && $envelopeExpenseAmount <= 0) {
            return;
        }

        $machine = FawryMachine::findOrCreateByCode($machineCode, $defaultMachineName);

        if ($fawryAmount > 0) {
            FawryTransaction::create([
                'fawry_machine_id' => $machine->id,
                'transaction_date' => $parsedDate->toDateString(),
                'type' => 'collection',
                'wallet_type' => 'cashout',
                'direction' => 'in',
                'amount' => $fawryAmount,
                'reference_type' => static::class,
                'reference_id' => $this->id,
                'notes' => "تحصيل فوري {$envelopeLabel} ({$parsedDate->format('Y-m-d')})",
            ]);
        }

        if ($envelopeExpenseAmount > 0) {
            FawryTransaction::create([
                'fawry_machine_id' => $machine->id,
                'transaction_date' => $parsedDate->toDateString(),
                'type' => 'envelope_expense',
                'wallet_type' => 'main',
                'direction' => 'out',
                'amount' => $envelopeExpenseAmount,
                'reference_type' => static::class,
                'reference_id' => $this->id,
                'notes' => "مصاريف {$envelopeLabel} من فوري ({$parsedDate->format('Y-m-d')})",
            ]);
        }
    }

    public function deleteLinkedTransactions(): void
    {
        $this->safeTransactions()->delete();
        $this->employeeTransactions()->delete();
        $this->fawryTransactions()->delete();
    }

    public function computeEnvelopeNetValues(): void
    {
        $cashNet = (float) $this->cash_total;
        $digitalNet = (float) $this->network_total;

        if (! $this->expenses_already_deducted) {
            if ($this->expenses_paid_from === 'cash') {
                $cashNet -= (float) ($this->expenses_total ?? 0);
            } else {
                $digitalNet -= (float) ($this->expenses_total ?? 0);
            }
        }

        [$this->net_cash_to_safe, $this->net_digital] = $this->applyAdjustmentOffsets($cashNet, $digitalNet);
    }

    public function syncEnvelopeExpenses(
        Carbon|string $date,
        string $envelopeLabel,
        string $fawryMachineCode,
        string $defaultMachineName,
    ): void {
        $parsedDate = $date instanceof Carbon ? $date : Carbon::parse($date);
        $items = $this->items()->get();
        if ($items->isEmpty()) {
            return;
        }

        $itemClass = get_class($items->first());
        $fawryMachineId = null;
        if (! $this->expenses_already_deducted && $this->expenses_paid_from === 'digital' && $this->digital_channel === 'fawry') {
            $fawryMachineId = FawryMachine::findOrCreateByCode($fawryMachineCode, $defaultMachineName)->id;
        }

        $categoryLabels = $itemClass::categoryLabels();

        foreach ($items as $item) {
            $amount = round((float) $item->amount, 2);
            $cash = 0.0;
            $instapay = 0.0;
            $wallet = 0.0;
            $fawry = 0.0;

            if ($this->expenses_already_deducted || $this->expenses_paid_from === 'cash') {
                $cash = $amount;
            } elseif ($this->digital_channel === 'instapay') {
                $instapay = $amount;
            } elseif ($this->digital_channel === 'wallet') {
                $wallet = $amount;
            } elseif ($this->digital_channel === 'fawry') {
                $fawry = $amount;
            } else {
                $cash = $amount;
            }

            $catLabel = $categoryLabels[$item->category] ?? $item->category;
            $title = $item->paid_to
                ? "{$catLabel} - {$item->paid_to} ({$envelopeLabel})"
                : "{$catLabel} ({$envelopeLabel})";

            Expense::updateOrCreate(
                [
                    'reference_type' => $itemClass,
                    'reference_id' => $item->id,
                ],
                [
                    'expense_date' => $parsedDate->toDateString(),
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
                ]
            );
        }
    }

    public function deleteItemExpenses(string $itemClass): void
    {
        $itemIds = $this->items()->pluck('id');
        if ($itemIds->isNotEmpty()) {
            Expense::where('reference_type', $itemClass)
                ->whereIn('reference_id', $itemIds)
                ->delete();
        }
    }
}
