<?php

namespace App\Support;

use App\Domains\Organizations\Models\Organization;
use App\Support\Contracts\FeatureResolver;

/**
 * Feature flag facade: checks whether a feature (CE or EE) is enabled.
 *
 * Delegates to the container-bound FeatureResolver (ConfigFeatureResolver in CE,
 * SubscriptionFeatureResolver in EE). Use static calls for convenience.
 */
class FeatureFlag
{
    private static function resolver(): FeatureResolver
    {
        return app(FeatureResolver::class);
    }

    public static function enabled(string $feature): bool
    {
        return self::resolver()->enabled($feature);
    }

    public static function disabled(string $feature): bool
    {
        return ! static::enabled($feature);
    }

    /**
     * @return array<string, bool>
     */
    public static function all(): array
    {
        return config('features', []);
    }

    public static function isSaas(): bool
    {
        return static::enabled('saas');
    }

    public static function isCommunity(): bool
    {
        return ! static::isSaas();
    }

    /**
     * Check if a feature is enabled for a specific organization.
     * A plan may allow analytics, but the organization can still opt out.
     */
    public static function enabledForOrg(string $feature, mixed $org): bool
    {
        if ($feature === 'analytical' && $org instanceof Organization
            && ($org->enabled_modules['analytical'] ?? null) === false) {
            return false;
        }

        return self::resolver()->enabledForOrg($feature, $org);
    }
}
