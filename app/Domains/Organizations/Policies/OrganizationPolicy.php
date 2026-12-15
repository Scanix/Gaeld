<?php

namespace App\Domains\Organizations\Policies;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Users\Models\User;
use App\Support\Contracts\OrganizationQuotaResolver;
use App\Support\Policies\BasePolicy;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;

/**
 * Authorization policy for organization-level operations (settings, members, billing).
 */
class OrganizationPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->hasCurrentOrganization($user);
    }

    public function view(User $user, Organization $organization): bool
    {
        return $this->userBelongsToOrg($user, $organization);
    }

    public function create(User $user): bool
    {
        $max = app(OrganizationQuotaResolver::class)->maxOrganizations($user);

        if ($max === -1 || $user->organizations()->count() < $max) {
            return true;
        }

        return Route::has('billing.index')
            && $user->organizations()->wherePivot('role', 'owner')->exists();
    }

    public function update(User $user, Organization $organization): bool
    {
        return $this->hasPermissionIn($user, $organization, Permission::OrganizationEdit);
    }

    public function delete(User $user, Organization $organization): bool
    {
        return $this->hasPermissionIn($user, $organization, Permission::OrganizationDelete);
    }

    public function manageUsers(User $user, Organization $organization): bool
    {
        return $this->hasPermissionIn($user, $organization, Permission::OrganizationManageUsers);
    }

    public function viewAuditLog(User $user, Organization $organization): bool
    {
        return $this->hasPermissionIn($user, $organization, Permission::OrganizationViewAuditLog);
    }

    private function hasPermissionIn(User $user, Organization $organization, Permission $permission): bool
    {
        if (! $this->userBelongsToOrg($user, $organization)) {
            return false;
        }

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        try {
            $registrar->setPermissionsTeamId($organization->id);

            // A user can administer one organization and only keep books for another.
            return $user->withoutRelations()->hasPermissionTo($permission);
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    /**
     * Check that the user is a member of the given organization.
     *
     * Unlike BasePolicy::belongsToOrganization(), this checks the Organization's
     * own ID (not organization_id) since the model IS the organization.
     */
    private function userBelongsToOrg(User $user, Organization $organization): bool
    {
        return $user->organizations()->where('organizations.id', $organization->id)->exists();
    }
}
