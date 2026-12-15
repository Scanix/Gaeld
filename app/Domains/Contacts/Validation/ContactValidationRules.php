<?php

namespace App\Domains\Contacts\Validation;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Support\Rules\Iban;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class ContactValidationRules
{
    /** @return array<string, mixed> */
    public static function store(): array
    {
        return [
            'type' => ['nullable', 'string', 'in:organization,individual'],
            'name' => ['required', 'string', 'max:255'],
            'salutation' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'country' => ['nullable', 'string', 'size:2'],
            'country_name' => ['nullable', 'string', 'max:100'],
            'vat_number' => ['nullable', 'string', 'max:50'],
            'default_expense_category' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'iban' => ['nullable', 'string', 'max:34', new Iban],
            'bic' => ['nullable', 'string', 'max:11'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'default_bank_account_id' => ['nullable', 'integer', self::activeBankAccount()],
            'default_cost_center_id' => self::defaultCostCenter(),
            'internal_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, mixed> */
    public static function update(): array
    {
        return [
            'type' => ['sometimes', 'nullable', 'string', 'in:organization,individual'],
            'name' => ['sometimes', 'string', 'max:255'],
            'salutation' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'country' => ['nullable', 'string', 'size:2'],
            'country_name' => ['nullable', 'string', 'max:100'],
            'vat_number' => ['nullable', 'string', 'max:50'],
            'default_expense_category' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'iban' => ['nullable', 'string', 'max:34', new Iban],
            'bic' => ['nullable', 'string', 'max:11'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'default_bank_account_id' => ['nullable', 'integer', self::activeBankAccount()],
            'default_cost_center_id' => self::defaultCostCenter(),
            'internal_notes' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public static function canAssignCostCenter(): bool
    {
        $organization = app(CurrentOrganization::class);

        return $organization->isBound()
            && Gate::allows('viewAny', Account::class)
            && CostCenterAssignment::enabled($organization->id());
    }

    /** @return array<int, mixed> */
    public static function defaultCostCenter(): array
    {
        return self::canAssignCostCenter()
            ? CostCenterAssignment::rules(app(CurrentOrganization::class)->id())
            : ['missing'];
    }

    /**
     * An active bank account of the current organization.
     */
    private static function activeBankAccount(): Exists
    {
        return Rule::exists('bank_accounts', 'id')
            ->where(fn ($query) => $query->where('organization_id', app(CurrentOrganization::class)->id()))
            ->where('is_active', true)
            ->whereNull('deleted_at');
    }
}
