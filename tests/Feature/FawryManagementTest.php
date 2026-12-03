<?php

namespace Tests\Feature;

use App\Models\BarEnvelope;
use App\Models\DailyEnvelope;
use App\Models\Debt;
use App\Models\DebtPayment;
use App\Models\Expense;
use App\Models\FawryMachine;
use App\Models\FawryTransaction;
use App\Models\Owner;
use App\Models\OwnerDeposit;
use App\Models\OwnerWithdrawal;
use App\Models\User;
use App\Services\FawryService;
use App\Services\SafeBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Tests\TestCase;

class FawryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_envelopes_credit_cashout_and_main_balance_supports_electricity_expenses(): void
    {
        $reception = FawryMachine::where('code', 'reception')->firstOrFail();
        $bar = FawryMachine::where('code', 'bar')->firstOrFail();

        // 1. Daily envelope credits Reception Cash Out; Bar envelope credits Bar Cash Out
        DailyEnvelope::create([
            'envelope_date' => '2026-12-03',
            'cash_total' => 1000,
            'network_instapay_total' => 500,
            'network_wallet_total' => 0,
            'network_fawry_total' => 600,
            'expenses_total' => 0,
            'expenses_paid_from' => 'cash',
            'expenses_already_deducted' => false,
        ]);

        BarEnvelope::create([
            'bar_date' => '2026-12-03',
            'cash_total' => 400,
            'network_instapay_total' => 0,
            'network_wallet_total' => 0,
            'network_fawry_total' => 300,
            'debts_total' => 0,
        ]);

        $this->assertEquals(600.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(0.0, $reception->fresh()->main_balance);
        $this->assertEquals(300.0, $bar->fresh()->cashout_balance);

        $fawryService = app(FawryService::class);
        $safeService = app(SafeBalanceService::class);

        $this->assertEquals(1400.0, $safeService->getCashBalance());
        $this->assertEquals(900.0, $safeService->getFawryBalance());

        // 2. Transfer 500 from Reception Cash Out -> Reception Main Balance
        $fawryService->transferCashoutToMain($reception->id, $reception->id, 500, '2026-12-03');
        $this->assertEquals(100.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(500.0, $reception->fresh()->main_balance);
        $this->assertEquals(900.0, $safeService->getFawryBalance());

        // 3. Recharge electricity 200 from Reception Main Balance
        $expense = $fawryService->recordMachineExpense(
            $reception->id,
            'electricity',
            'شحن كهرباء عداد الجيم',
            200,
            '2026-12-03',
        );

        $this->assertEquals(300.0, $reception->fresh()->main_balance);
        $this->assertEquals(700.0, $safeService->getFawryBalance());
        $this->assertEquals(200.0, (float) $expense->amount);
        $this->assertEquals(1400.0, $safeService->getCashBalance());

        // 4. Top up Bar Main Balance 250 from Safe Cash
        $fawryService->topupMainBalance($bar->id, 250, 'cash', '2026-12-03');
        $this->assertEquals(250.0, $bar->fresh()->main_balance);
        $this->assertEquals(1150.0, $safeService->getCashBalance());
        $this->assertEquals(950.0, $safeService->getFawryBalance());

        // 5. Withdraw 100 from Bar Cash Out to Safe Cash
        $fawryService->withdrawCashoutToSafe($bar->id, 100, 'cash', '2026-12-03');
        $this->assertEquals(200.0, $bar->fresh()->cashout_balance);
        $this->assertEquals(1250.0, $safeService->getCashBalance());
        $this->assertEquals(850.0, $safeService->getFawryBalance());

        // Verify total across both machines matches Safe Fawry balance (100+300 + 200+250 = 850)
        $machinesTotal = $reception->fresh()->total_balance + $bar->fresh()->total_balance;
        $this->assertEquals($safeService->getFawryBalance(), $machinesTotal);
        $this->assertEquals($safeService->getDigitalBalance(), $safeService->getBalanceAsOf(now(), 'digital'));
        $this->assertEquals($safeService->getCashBalance(), $safeService->getBalanceAsOf(now(), 'cash'));

        // 6. Deleting the electricity expense restores machine Main balance
        $expense->delete();
        $this->assertEquals(500.0, $reception->fresh()->main_balance);
        $this->assertEquals(1050.0, $safeService->getFawryBalance());
    }

    public function test_cannot_spend_more_than_machine_main_balance(): void
    {
        $reception = FawryMachine::where('code', 'reception')->firstOrFail();

        DailyEnvelope::create([
            'envelope_date' => '2026-12-03',
            'cash_total' => 0,
            'network_instapay_total' => 0,
            'network_wallet_total' => 0,
            'network_fawry_total' => 500, // in cashout, NOT main!
            'expenses_total' => 0,
            'expenses_paid_from' => 'cash',
            'expenses_already_deducted' => false,
        ]);

        $this->expectException(InvalidArgumentException::class);

        // Cash Out has 500, Main Balance is 0 -> must fail!
        app(FawryService::class)->recordMachineExpense(
            $reception->id,
            'electricity',
            'شحن كهرباء',
            100,
            '2026-12-03',
        );
    }

    public function test_fawry_policies_enforce_roles(): void
    {
        $admin = new User(['role' => 'owner_admin', 'is_active' => true]);
        $accountant = new User(['role' => 'accountant', 'is_active' => true]);
        $viewer = new User(['role' => 'viewer', 'is_active' => true]);

        $this->assertTrue(Gate::forUser($viewer)->allows('viewAny', FawryMachine::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', FawryTransaction::class));
        $this->assertTrue(Gate::forUser($accountant)->allows('create', FawryTransaction::class));
        $this->assertFalse(Gate::forUser($accountant)->allows('create', FawryMachine::class));
        $this->assertTrue(Gate::forUser($admin)->allows('create', FawryMachine::class));
    }

    public function test_owner_deposits_withdrawals_debt_payments_and_envelope_fawry_expenses_sync_with_machines(): void
    {
        $reception = FawryMachine::where('code', 'reception')->firstOrFail();
        $bar = FawryMachine::where('code', 'bar')->firstOrFail();
        $safeService = app(SafeBalanceService::class);

        // 1. OwnerDeposit defaults to Reception main balance and keeps SafeBalanceService aligned
        $deposit = OwnerDeposit::create([
            'deposit_date' => '2026-12-03',
            'cash_amount' => 0,
            'instapay_amount' => 0,
            'wallet_amount' => 0,
            'fawry_amount' => 2000,
            'notes' => 'رصيد مكنة فوري ريسبشن',
        ]);

        $this->assertEquals($reception->id, $deposit->fresh()->fawry_machine_id);
        $this->assertEquals('main', $deposit->fresh()->fawry_wallet_type);
        $this->assertEquals(2000.0, $reception->fresh()->main_balance);
        $this->assertEquals(0.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(2000.0, $safeService->getFawryBalance());

        // 2. DailyEnvelope adds 600 Fawry collection to Cash Out and deducts 150 direct Fawry expense from Main
        $envelope = DailyEnvelope::create([
            'envelope_date' => '2026-12-03',
            'cash_total' => 500,
            'network_instapay_total' => 0,
            'network_wallet_total' => 0,
            'network_fawry_total' => 600,
            'expenses_total' => 150,
            'expenses_paid_from' => 'digital',
            'digital_channel' => 'fawry',
            'expenses_already_deducted' => false,
        ]);

        // Reception Main = 2000 - 150 = 1850; Cash Out = 600; Safe = 2450
        $this->assertEquals(1850.0, $reception->fresh()->main_balance);
        $this->assertEquals(600.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(2450.0, $safeService->getFawryBalance());
        $this->assertEquals(
            $safeService->getFawryBalance(),
            round($reception->fresh()->total_balance + $bar->fresh()->total_balance, 2)
        );

        // 3. OwnerWithdrawal from Fawry deducts from Reception Cash Out
        $owner = Owner::create([
            'name' => 'شريك اختبار',
            'share_percentage' => 100,
            'is_active' => true,
        ]);

        $withdrawal = OwnerWithdrawal::create([
            'owner_id' => $owner->id,
            'withdrawal_date' => '2026-12-03',
            'cash_amount' => 0,
            'instapay_amount' => 0,
            'wallet_amount' => 0,
            'fawry_amount' => 100,
            'reason' => 'مسحوبات',
        ]);

        // Reception Cash Out = 600 - 100 = 500; Safe = 2350
        $this->assertEquals(500.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(2350.0, $safeService->getFawryBalance());

        // 4. Receivable DebtPayment via Fawry credits Reception Cash Out
        $debt = Debt::create([
            'direction' => 'receivable',
            'type' => 'irregular_debt',
            'title' => 'مديونية اختبار',
            'creditor_or_debtor_name' => 'عميل',
            'total_amount' => 250,
            'remaining_amount' => 250,
            'start_date' => '2026-12-03',
            'status' => 'active',
        ]);

        $debtPayment = DebtPayment::create([
            'debt_id' => $debt->id,
            'payment_date' => '2026-12-03',
            'cash_amount' => 0,
            'instapay_amount' => 0,
            'wallet_amount' => 0,
            'fawry_amount' => 250,
        ]);

        // Reception Cash Out = 500 + 250 = 750; Safe = 2600
        $this->assertEquals(750.0, $reception->fresh()->cashout_balance);
        $this->assertEquals(2600.0, $safeService->getFawryBalance());
        $this->assertEquals(
            $safeService->getFawryBalance(),
            round($reception->fresh()->total_balance + $bar->fresh()->total_balance, 2)
        );

        // 4b. Updating OwnerDeposit to Bar Cash Out moves balance cleanly without changing Safe total
        $deposit->update([
            'fawry_machine_id' => $bar->id,
            'fawry_wallet_type' => 'cashout',
        ]);
        $this->assertEquals(0.0, $bar->fresh()->main_balance);
        $this->assertEquals(2000.0, $bar->fresh()->cashout_balance);
        $this->assertEquals(600.0, $reception->fresh()->total_balance);
        $this->assertEquals(2600.0, $safeService->getFawryBalance());

        // 5. Deleting synced records restores balances completely
        $debtPayment->delete();
        $withdrawal->delete();
        $envelope->delete();
        $deposit->delete();

        $this->assertEquals(0.0, $reception->fresh()->total_balance);
        $this->assertEquals(0.0, $safeService->getFawryBalance());
    }
}
