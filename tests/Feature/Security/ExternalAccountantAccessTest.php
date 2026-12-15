<?php

namespace Tests\Feature\Security;

use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\Role;
use App\Domains\Organizations\Services\CurrentOrganization;
use RuntimeException;
use Spatie\Permission\Models\Role as SpatieRole;
use Tests\Security\SecurityTestCase;

class ExternalAccountantAccessTest extends SecurityTestCase
{
    public function test_external_access_is_scoped_to_the_books_without_administration_or_approval(): void
    {
        $user = $this->createUserInOrg($this->orgA, Role::ExternalAccountant->value);
        $this->actingAs($user)->withSession(['current_organization_id' => $this->orgA->id]);
        app(CurrentOrganization::class)->set($this->orgA);

        foreach ([Permission::AccountingCreate, Permission::AccountingEdit, Permission::AccountingCloseYear,
            Permission::BankingView, Permission::BankingImport, Permission::BankingReconcile,
            Permission::ExpensesEdit, Permission::InvoicingRecordPayment, Permission::ReportingView] as $allowed) {
            $this->assertTrue($user->hasPermissionTo($allowed), $allowed->value);
        }
        foreach ([Permission::BankingPreparePayments, Permission::ExpensesApprove, Permission::PayrollView,
            Permission::OrganizationEdit, Permission::OrganizationManageUsers, Permission::OrganizationDelete] as $denied) {
            $this->assertFalse($user->hasPermissionTo($denied), $denied->value);
        }

        $expense = Expense::factory()->create(['organization_id' => $this->orgA->id, 'status' => ExpenseStatus::Pending]);
        $this->assertTrue($user->can('update', $expense));
        $this->postJson("/expenses/{$expense->id}/approve")->assertForbidden();
        $this->postJson("/expenses/{$expense->id}/unapprove")->assertForbidden();
        $this->assertSame(ExpenseStatus::Pending, $expense->refresh()->status);
        $other = Expense::factory()->create(['organization_id' => $this->orgB->id]);
        $this->assertFalse($user->can('update', $other));
    }

    public function test_read_only_access_allows_a_vat_export_but_not_a_settlement_entry(): void
    {
        $dates = ['from_date' => '2026-01-01', 'to_date' => '2026-03-31'];
        foreach ([Role::Viewer, Role::ExternalAccountant] as $role) {
            $user = $this->createUserInOrg($this->orgA, $role->value);
            $this->actingAs($user)->withSession(['current_organization_id' => $this->orgA->id]);
            $this->get(route('reports.vat.export', ['format' => 'csv'] + $dates))
                ->assertOk()->assertStreamed();
            if ($role === Role::Viewer) {
                $this->postJson(route('reports.vat.settlement'), $dates)->assertForbidden();
            }
        }
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_only_owners_and_administrators_can_prepare_outgoing_files(): void
    {
        foreach (Role::cases() as $role) {
            $user = $this->createUserInOrg($this->orgA, $role->value);
            $this->actingAs($user)->withSession(['current_organization_id' => $this->orgA->id]);
            $allowed = in_array($role, [Role::Owner, Role::Admin], true);
            $this->get('/payments/outgoing')->assertStatus($allowed ? 200 : 403);
            $this->postJson('/payments/outgoing/download')->assertStatus($allowed ? 422 : 403);
        }
    }

    public function test_admin_rights_elsewhere_do_not_grant_payment_access(): void
    {
        $user = $this->createUserInOrg($this->orgA, Role::ExternalAccountant->value);
        $this->orgB->users()->attach($user->id, ['role' => 'admin']);
        $this->assignOrganizationRole($user, $this->orgB, 'admin');
        $this->actingAs($user)->withSession(['current_organization_id' => $this->orgB->id])
            ->get('/payments/outgoing')->assertOk();
        $this->assertTrue($user->can('manageUsers', $this->orgB));
        foreach (['update', 'manageUsers', 'viewAuditLog', 'delete'] as $ability) {
            $this->assertFalse($user->can($ability, $this->orgA), $ability);
        }
        $this->assertTrue($user->hasPermissionTo(Permission::BankingPreparePayments));
        $this->post("/organizations/{$this->orgA->id}/switch")->assertSessionHas('current_organization_id', $this->orgA->id);
        $this->postJson('/payments/outgoing/download')->assertForbidden();
    }

    public function test_access_migration_is_repeatable_and_protects_assigned_roles(): void
    {
        $migration = require database_path('migrations/2026_12_15_000656_add_external_accountant_and_outgoing_payment_permission.php');
        $migration->down();
        $this->assertDatabaseMissing('roles', ['name' => Role::ExternalAccountant->value]);
        $migration->up();
        $migration->up();
        $role = SpatieRole::findByName(Role::ExternalAccountant->value, 'web');
        $this->assertEqualsCanonicalizing(Role::ExternalAccountant->permissionValues(), $role->permissions->pluck('name')->all());
        $this->createUserInOrg($this->orgA, Role::ExternalAccountant->value);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Reassign external accountants');
        $migration->down();
    }
}
