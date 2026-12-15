<?php

namespace App\Domains\Accounting\Support;

use Illuminate\Support\Facades\Lang;

/**
 * Resolves a localized display name for an account code.
 *
 * Seeded system accounts have translations under `lang/{locale}/accounts.php`;
 * imported or renamed accounts retain their own label, even on a standard code.
 */
final class AccountDisplayName
{
    public static function for(string $code, ?string $fallback = null): string
    {
        $key = 'accounts.'.$code;

        if (filled($fallback) && $fallback !== Lang::get($key, [], 'en')) {
            return $fallback;
        }

        if (Lang::has($key)) {
            return (string) __($key);
        }

        return $code;
    }
}
