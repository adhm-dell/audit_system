<?php

namespace Tests\Feature;

use App\Filament\Pages\DatabaseManagement;
use App\Filament\Pages\NotificationSettings;
use App\Models\BarEnvelope;
use App\Models\DailyEnvelope;
use App\Models\Debt;
use App\Models\DebtPayment;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Owner;
use App\Models\OwnerDeposit;
use App\Models\OwnerWithdrawal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class PolicyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_policies_are_enforced_without_bypass(): void
    {
        $admin = new User(['role' => 'owner_admin', 'is_active' => true]);
        $accountant = new User(['role' => 'accountant', 'is_active' => true]);
        $viewer = new User(['role' => 'viewer', 'is_active' => true]);

        // Viewer can view, cannot create/update/delete operational records
        $this->assertTrue(Gate::forUser($viewer)->allows('viewAny', Expense::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', Expense::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', BarEnvelope::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', DailyEnvelope::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', OwnerDeposit::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', OwnerWithdrawal::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', DebtPayment::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', Employee::class));
        $this->assertFalse(Gate::forUser($viewer)->allows('viewAny', User::class));

        // Accountant can create/update operational records, cannot delete or manage users/owners
        $this->assertTrue(Gate::forUser($accountant)->allows('create', Expense::class));
        $this->assertTrue(Gate::forUser($accountant)->allows('update', new Expense()));
        $this->assertFalse(Gate::forUser($accountant)->allows('delete', new Expense()));
        $this->assertTrue(Gate::forUser($accountant)->allows('create', BarEnvelope::class));
        $this->assertFalse(Gate::forUser($accountant)->allows('delete', new BarEnvelope()));
        $this->assertFalse(Gate::forUser($accountant)->allows('create', Owner::class));
        $this->assertFalse(Gate::forUser($accountant)->allows('update', new Debt()));
        $this->assertFalse(Gate::forUser($accountant)->allows('viewAny', User::class));

        // Owner Admin has full permissions (except deleting users per UserPolicy)
        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', User::class));
        $this->assertTrue(Gate::forUser($admin)->allows('create', User::class));
        $this->assertFalse(Gate::forUser($admin)->allows('delete', new User()));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', new Expense()));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', new BarEnvelope()));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Owner::class));
    }

    public function test_admin_pages_are_restricted_to_owner_admin(): void
    {
        $admin = new User(['role' => 'owner_admin', 'is_active' => true]);
        $accountant = new User(['role' => 'accountant', 'is_active' => true]);
        $viewer = new User(['role' => 'viewer', 'is_active' => true]);

        $this->actingAs($admin);
        $this->assertTrue(DatabaseManagement::canAccess());
        $this->assertTrue(NotificationSettings::canAccess());

        $this->actingAs($accountant);
        $this->assertFalse(DatabaseManagement::canAccess());
        $this->assertFalse(NotificationSettings::canAccess());

        $this->actingAs($viewer);
        $this->assertFalse(DatabaseManagement::canAccess());
        $this->assertFalse(NotificationSettings::canAccess());
    }
}
