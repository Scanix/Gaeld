<?php

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = SpatiePermission::findOrCreate(Permission::BankingPreparePayments->value, 'web');

        foreach ([Role::Owner, Role::Admin] as $role) {
            SpatieRole::whereNull('organization_id')->where('name', $role->value)->where('guard_name', 'web')->firstOrFail()->givePermissionTo($permission);
        }

        SpatieRole::firstOrCreate(['organization_id' => null, 'name' => Role::ExternalAccountant->value, 'guard_name' => 'web'])
            ->syncPermissions(Role::ExternalAccountant->permissionValues());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $name = Role::ExternalAccountant->value;
        if (DB::table('organization_users')->where('role', $name)->exists()
            || DB::table('organization_invitations')->where('role', $name)->exists()) {
            throw new RuntimeException('Reassign external accountants and resolve their invitations before rolling back.');
        }

        SpatieRole::whereNull('organization_id')->where('name', $name)->where('guard_name', 'web')->delete();
        SpatiePermission::where('name', Permission::BankingPreparePayments->value)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
