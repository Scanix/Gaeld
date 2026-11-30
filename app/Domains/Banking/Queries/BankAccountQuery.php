<?php

namespace App\Domains\Banking\Queries;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Support\QueryBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BankAccountQuery
{
    public static function forgetSelectCache(string $organizationId): void
    {
        Cache::tags(["org:{$organizationId}:banking"])
            ->forget("bank_accounts_select:{$organizationId}");
    }

    /**
     * @return LengthAwarePaginator<int, BankAccount>
     */
    public static function list(Request $request, int $perPage = 25): LengthAwarePaginator
    {
        return QueryBuilder::for(
            BankAccount::query()->with('ledgerAccount'),
            $request,
        )
            ->allowedSorts(['name', 'iban', 'currency', 'created_at'], 'name', 'asc')
            ->searchable(['name', 'iban'])
            ->apply()
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Active accounts that can receive invoice payments (with an IBAN or QR-IBAN).
     *
     * @return Collection<int, BankAccount>
     */
    public static function forInvoicing(): Collection
    {
        return BankAccount::where('organization_id', app(CurrentOrganization::class)->id())
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereNotNull('qr_iban')->where('qr_iban', '!=', ''))
                ->orWhere(fn ($query) => $query->whereNotNull('iban')->where('iban', '!=', '')))
            ->select('id', 'name', 'bank_name', 'iban', 'qr_iban', 'currency', 'is_default_for_invoicing')
            ->orderByDesc('is_default_for_invoicing')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, BankAccount>
     */
    public static function forSelect(): Collection
    {
        $orgId = app(CurrentOrganization::class)->id();

        return Cache::tags(["org:{$orgId}:banking"])->remember(
            "bank_accounts_select:{$orgId}",
            600,
            fn () => BankAccount::where('organization_id', $orgId)
                ->where('is_active', true)
                ->select('id', 'account_id', 'name', 'iban', 'currency')
                ->with('ledgerAccount:id,code')
                ->orderBy('name')
                ->get()
        );
    }
}
