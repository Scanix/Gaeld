<?php

namespace App\Domains\Accounting\Support;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Support\FeatureFlag;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CostCenterAssignment
{
    public static function visible(?string $organizationId = null): bool
    {
        $current = app(CurrentOrganization::class);

        return $current->isBound()
            && self::enabled($organizationId ?? $current->id())
            && Gate::allows('viewAny', Account::class);
    }

    public static function enabled(string $organizationId): bool
    {
        if (FeatureFlag::disabled('analytical')) {
            return false;
        }

        $current = app(CurrentOrganization::class);
        if ($current->isBound() && $current->id() !== $organizationId) {
            return false;
        }

        $org = $current->isBound() ? $current->get() : Organization::query()->find($organizationId);

        return $org !== null && FeatureFlag::enabledForOrg('analytical', $org);
    }

    /** @return array<int, array{id: int, code: string, name: string}> */
    public static function options(string $organizationId): array
    {
        if (! self::enabled($organizationId)) {
            return [];
        }

        return CostCenter::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (CostCenter $center): array => [
                'id' => (int) $center->id,
                'code' => (string) $center->code,
                'name' => (string) $center->name,
            ])->values()->all();
    }

    /** @return list<mixed> */
    public static function rules(string $organizationId): array
    {
        if (! self::enabled($organizationId)) {
            return ['bail', 'nullable', 'integer', 'prohibited'];
        }

        return [
            'bail', 'nullable', 'numeric', 'integer', 'min:1', 'regex:/^[1-9][0-9]*$/D',
            Rule::exists('cost_centers', 'id')->where('organization_id', $organizationId)->where('is_active', true),
        ];
    }

    public static function active(string $organizationId, int|string|null $id): ?string
    {
        if ($id === null || ! self::enabled($organizationId)) {
            return null;
        }

        $active = CostCenter::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereKey($id)
            ->exists();

        return $active ? (string) $id : null;
    }
}
