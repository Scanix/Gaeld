<?php

namespace App\Domains\Invoicing\Support;

use App\Domains\Api\Enums\TokenType;
use App\Domains\Api\Models\PersonalAccessToken;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/** Recheck the request's current scope while the write transaction holds the membership or token. */
final class InvoiceWriteGuard
{
    public static function authorize(string $organizationId, string $ability, ?Invoice $invoice = null, bool $finalize = false): void
    {
        abort_unless(DB::transactionLevel() > 0 && app(CurrentOrganization::class)->id() === $organizationId, 403);
        abort_if($invoice !== null && $invoice->organization_id !== $organizationId, 403);
        $user = request()->user();
        abort_if($user === null, 403);
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $locked = PersonalAccessToken::query()
                ->whereKey($token->getKey())
                ->where('organization_id', $organizationId)
                ->sharedLock()
                ->first();
            abort_unless($locked && $locked->type === $token->type
                && hash_equals($locked->token, $token->token)
                && $locked->tokenable_id === $token->tokenable_id && $locked->tokenable_type === $token->tokenable_type
                && $locked->abilities === $token->abilities && ! $locked->expires_at?->isPast(), 403);
        }

        if (! $token instanceof PersonalAccessToken || $token->type !== TokenType::Organization) {
            $membership = DB::table('organization_users')
                ->where('organization_id', $organizationId)
                ->where('user_id', $user->getKey())
                ->sharedLock()
                ->first(['user_id']);
            abort_if($membership === null, 403);
        }

        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();
        try {
            $registrar->setPermissionsTeamId($organizationId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            if ($ability === 'creditNote' || $ability === 'duplicate') {
                Gate::authorize('view', $invoice);
            }
            Gate::authorize($ability, $invoice ?? Invoice::class);
            if ($finalize) {
                abort_unless($user->hasPermissionTo(Permission::InvoicingFinalize), 403);
            }
        } finally {
            $registrar->setPermissionsTeamId($previousTeam);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }
}
