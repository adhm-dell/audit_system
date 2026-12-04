<?php

namespace Tests\Feature;

use App\Models\BarEnvelope;
use App\Models\BarEnvelopeItem;
use App\Models\DailyEnvelope;
use App\Models\DailyEnvelopeItem;
use App\Models\Expense;
use App\Models\FawryMachine;
use App\Services\SafeBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnvelopeExpensesSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_and_bar_envelope_items_appear_in_expenses_without_double_counting_safe_or_fawry(): void
    {
        $safe = app(SafeBalanceService::class);
        $barMachine = FawryMachine::where('code', 'bar')->firstOrFail();

        // 1. Reception DailyEnvelope with cash expense item
        $daily = DailyEnvelope::create([
            'envelope_date' => '2026-12-04',
            'cash_total' => 2000,
            'network_instapay_total' => 500,
            'expenses_paid_from' => 'cash',
            'expenses_already_deducted' => false,
        ]);

        $dailyItem = DailyEnvelopeItem::create([
            'daily_envelope_id' => $daily->id,
            'category' => 'utilities',
            'amount' => 300,
            'paid_to' => 'شركة المياه',
        ]);

        // Safe cash = 2000 - 300 = 1700 (NOT 1400!), Instapay = 500
        $this->assertEquals(1700.0, $safe->getCashBalance());
        $this->assertEquals(500.0, $safe->getInstapayBalance());

        // Expense record exists for the item and displays in Expenses
        $dailyExpense = Expense::where('reference_type', DailyEnvelopeItem::class)
            ->where('reference_id', $dailyItem->id)
            ->first();
        $this->assertNotNull($dailyExpense);
        $this->assertEquals(300.0, $dailyExpense->total_amount);
        $this->assertEquals('ظرف الريسبشن', $dailyExpense->source_label);

        // 2. BarEnvelope with Fawry digital expense item
        $bar = BarEnvelope::create([
            'bar_date' => '2026-12-04',
            'cash_total' => 1000,
            'network_fawry_total' => 400,
            'expenses_paid_from' => 'digital',
            'digital_channel' => 'fawry',
            'expenses_already_deducted' => false,
        ]);

        $barItem = BarEnvelopeItem::create([
            'bar_envelope_id' => $bar->id,
            'category' => 'operational',
            'amount' => 150,
            'paid_to' => 'بن',
        ]);

        // Safe cash = 1700 + 1000 = 2700; Fawry = 400 - 150 = 250 (NOT 100!)
        $this->assertEquals(2700.0, $safe->getCashBalance());
        $this->assertEquals(250.0, $safe->getFawryBalance());
        $this->assertEquals(250.0, $barMachine->fresh()->total_balance);

        $barExpense = Expense::where('reference_type', BarEnvelopeItem::class)
            ->where('reference_id', $barItem->id)
            ->first();
        $this->assertNotNull($barExpense);
        $this->assertEquals(150.0, $barExpense->total_amount);
        $this->assertEquals('ظرف البار', $barExpense->source_label);

        // Total expenses = 300 + 150 = 450
        $this->assertEquals(450.0, (float) Expense::sum('amount'));

        // 3. Deleting an item removes its Expense and restores envelope net/safe
        $barItem->delete();
        $this->assertNull($barExpense->fresh());
        $this->assertEquals(400.0, $safe->getFawryBalance());

        // 4. Deleting the entire DailyEnvelope deletes its linked Expense rows too
        $daily->delete();
        $this->assertNull($dailyExpense->fresh());
        $this->assertEquals(0, Expense::count());
        $this->assertEquals(1000.0, $safe->getCashBalance());
    }
}
