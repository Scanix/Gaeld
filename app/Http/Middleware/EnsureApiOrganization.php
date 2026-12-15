<?php

namespace App\Http\Middleware;

use App\Domains\Api\Enums\TokenType;
use App\Domains\Api\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Users\Models\User;
use App\Http\Middleware\Api\TokenPermissionMap;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the organization for API requests from the Sanctum token's
 * `organization_id` and binds it to the CurrentOrganization singleton.
 */
class EnsureApiOrganization
{
    public function __construct(
        private CurrentOrganization $currentOrganization,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token || ! $token->organization_id) {
            Log::channel('security')->warning('API token has no organization', [
                'method' => $request->method(),
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'Token is not associated with an organization.',
                'code' => 'forbidden',
            ], 403);
        }

        $org = $this->resolveOrganization($request, $token);

        if (! $org) {
            Log::channel('security')->warning('API token organization access denied', [
                'token_id' => $token->id,
                'organization_id' => $token->organization_id,
                'method' => $request->method(),
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'Organization not found or access denied.',
                'code' => 'forbidden',
            ], 403);
        }

        $this->currentOrganization->set($org);

        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Model
                && $parameter->getAttribute('organization_id') !== null
                && (string) $parameter->getAttribute('organization_id') !== (string) $org->id) {
                Log::channel('security')->warning('API cross-organization access denied', [
                    'token_id' => $token->id,
                    'organization_id' => $org->id,
                    'resource_organization_id' => $parameter->getAttribute('organization_id'),
                    'resource_type' => $parameter::class,
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return response()->json([
                    'message' => 'Resource not found.',
                    'code' => 'not_found',
                ], 404);
            }
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);
        $request->user()->unsetRelation('roles')->unsetRelation('permissions');

        // Register a Gate::before callback so that token abilities are enforced.
        // For organization tokens, this also bypasses policies' org-membership checks.
        $this->registerTokenAbilityGate($token->type);

        return $next($request);
    }

    private function resolveOrganization(Request $request, \Laravel\Sanctum\PersonalAccessToken $token): ?Organization
    {
        if ($token->type === TokenType::Organization) {
            return Organization::find($token->organization_id);
        }

        // NOTE (M-10): Personal tokens scoped to an organization are NOT automatically
        // revoked when a user is removed from that organization. The membership check
        // below prevents access after removal, but existing tokens remain in the DB
        // until they expire or are manually deleted. A background job or observer on
        // the org_user pivot detach event should purge orphaned tokens in a future release.
        return $request->user()
            ->organizations()
            ->where('organizations.id', $token->organization_id)
            ->first();
    }

    /**
     * For organization tokens, bypass the policy entirely and let
     * hasPermissionTo (which checks token abilities) be the sole gate.
     * For personal tokens, additionally check token abilities.
     * Data isolation is enforced by the BelongsToOrganization scope.
     */
    private function registerTokenAbilityGate(TokenType $tokenType): void
    {
        $permissionMap = TokenPermissionMap::get();

        Gate::before(function (User $user, string $ability, array $arguments) use ($permissionMap, $tokenType) {
            $token = $user->currentAccessToken();

            if (! $token instanceof PersonalAccessToken) {
                return null;
            }

            // Wildcard token — allow all actions
            if (in_array('*', $token->abilities)) {
                return $tokenType === TokenType::Organization ? true : null;
            }

            // Resolve the required Spatie permission from the gate context
            $model = $arguments[0] ?? null;
            $modelClass = is_object($model) ? get_class($model) : $model;
            $permission = $permissionMap[$modelClass][$ability] ?? null;

            if ($permission === null) {
                return null; // unmapped — let the policy decide
            }

            if (! $token->can($permission->value)) {
                return false;
            }

            // For org tokens, grant access directly (bypass policy)
            // For personal tokens, return null to let the policy also check
            return $tokenType === TokenType::Organization ? true : null;
        });
    }
}
