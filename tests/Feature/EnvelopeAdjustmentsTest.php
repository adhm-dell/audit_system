<?php

namespace Tests\Feature;

use App\Models\BarEnvelope;
use App\Models\DailyEnvelope;
use App\Models\Employee;
use App\Models\EmployeeTransaction;
use App\Models\SafeTransaction;
use App\Services\SafeBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnvelopeAdjustmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_envelope_shortage_and_surplus_adjust_safe_balances_and_optional_employee_deduction(): void
    {
        $employee = Employee::create([
            'name' => 'أحمد علي',
            'role' => 'reception',
            'monthly_salary' => 3000,
            'hire_date' => '2026-01-01',
            'is_active' => true,
        ]);

        // Cash shortage (100) deducted from employee, Network surplus (50) added to digital
        $envelope = DailyEnvelope::create([
            'envelope_date' => '2026-12-03',
            'cash_total' => 2000,
            'network_instapay_total' => 500,
            'network_wallet_total' => 300,
            'network_fawry_total' => 200,
            'expenses_total' => 100,
            'expenses_paid_from' => 'cash',
            'expenses_already_deducted' => false,
            'shortage_amount' => 100,
            'shortage_source' => 'cash',
            'shortage_employee_id' => $employee->id,
            'surplus_amount' => 50,
            'surplus_source' => 'digital',
        ]);

        // Net cash: 2000 - 100 (expenses) - 100 (shortage) = 1800
        // Net digital: 1000 + 50 (surplus) = 1050
        $this->assertEquals(1800.0, (float) $envelope->net_cash_to_safe);
        $this->assertEquals(1050.0, (float) $envelope->net_digital);

        $balanceService = app(SafeBalanceService::class);
        $this->assertEquals(1800.0, $balanceService->getCashBalance());
        $this->assertEquals(1050.0, $balanceService->getDigitalBalance());
        $this->assertEquals(500.0, $balanceService->getInstapayBalance());
        $this->assertEquals(1800.0, $balanceService->getBalanceAsOf(Carbon::parse('2026-12-03'), 'cash'));
        $this->assertEquals(1050.0, $balanceService->getBalanceAsOf(Carbon::parse('2026-12-03'), 'digital'));

        // Employee deduction created and reflected in net salary
        $this->assertSame(1, EmployeeTransaction::where('employee_id', $employee->id)->count());
        $this->assertEquals(2900.0, $employee->getNetSalaryForMonth(12, 2026));

        // Edit envelope: switch shortage to network (250) and clear employee (optional!)
        $envelope->update([
            'shortage_amount' => 250,
            'shortage_source' => 'digital',
            'shortage_employee_id' => null,
            'surplus_amount' => 40,
            'surplus_source' => 'cash',
        ]);

        $envelope->refresh();
        // Net cash: 2000 - 100 (expenses) + 40 (surplus) = 1940
        // Net digital: 1000 - 250 (network shortage) = 750
        $this->assertEquals(1940.0, (float) $envelope->net_cash_to_safe);
        $this->assertEquals(750.0, (float) $envelope->net_digital);
        $this->assertEquals(1940.0, $balanceService->getCashBalance());
        $this->assertEquals(750.0, $balanceService->getDigitalBalance());
        $this->assertSame(0, EmployeeTransaction::count());
        $this->assertEquals(3000.0, $employee->getNetSalaryForMonth(12, 2026));

        // Delete envelope: cleans up safe transactions
        $envelope->delete();
        $this->assertSame(0, SafeTransaction::count());
        $this->assertEquals(0.0, $balanceService->getCashBalance());
        $this->assertEquals(0.0, $balanceService->getDigitalBalance());
    }

    public function test_bar_envelope_network_shortage_and_cash_surplus_without_employee(): void
    {
        $barEmployee = Employee::create([
            'name' => 'محمود حسن',
            'role' => 'worker',
            'monthly_salary' => 2500,
            'hire_date' => '2026-01-01',
            'is_active' => true,
        ]);

        // Network shortage without assigning an employee
        $bar = BarEnvelope::create([
            'bar_date' => '2026-12-03',
            'cash_total' => 1200,
            'network_instapay_total' => 400,
            'network_wallet_total' => 200,
            'network_fawry_total' => 0,
            'debts_total' => 0,
            'shortage_amount' => 75,
            'shortage_source' => 'digital',
            'shortage_employee_id' => null,
            'surplus_amount' => 25,
            'surplus_source' => 'cash',
        ]);

        $this->assertEquals(1225.0, (float) $bar->net_cash_to_safe);
        $this->assertEquals(525.0, (float) $bar->net_digital);
        $this->assertSame(0, EmployeeTransaction::count());

        $balanceService = app(SafeBalanceService::class);
        $this->assertEquals(1225.0, $balanceService->getCashBalance());
        $this->assertEquals(525.0, $balanceService->getDigitalBalance());
        $this->assertEquals(1225.0, $balanceService->getBalanceAsOf(Carbon::parse('2026-12-03'), 'cash'));
        $this->assertEquals(525.0, $balanceService->getBalanceAsOf(Carbon::parse('2026-12-03'), 'digital'));

        // Assign employee on update -> creates deduction; deleting bar envelope removes it
        $bar->update([
            'shortage_employee_id' => $barEmployee->id,
        ]);

        $this->assertSame(1, EmployeeTransaction::where('employee_id', $barEmployee->id)->count());
        $this->assertEquals(2425.0, $barEmployee->getNetSalaryForMonth(12, 2026));

        $bar->delete();
        $this->assertSame(0, EmployeeTransaction::count());
        $this->assertSame(0, SafeTransaction::count());
        $this->assertEquals(0.0, $balanceService->getDigitalBalance());
    }
}
