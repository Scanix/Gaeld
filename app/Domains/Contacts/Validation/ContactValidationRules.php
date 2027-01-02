<?php

namespace App\Domains\Contacts\Validation;

use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Support\Rules\Iban;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class ContactValidationRules
{
    /** @return array<string, mixed> */
    public static function store(?string $exceptUuid = null): array
    {
        return [
            'type' => ['nullable', 'string', 'in:organization,individual'],
            'name' => ['required', 'string', 'max:255'],
            'customer_number' => self::customerNumber($exceptUuid),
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
    public static function update(?string $exceptUuid = null): array
    {
        return [
            'type' => ['sometimes', 'nullable', 'string', 'in:organization,individual'],
            'name' => ['sometimes', 'string', 'max:255'],
            'customer_number' => self::customerNumber($exceptUuid),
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

    /**
     * Unique within the organization regardless of case. Deleted contacts keep
     * their number, so restoring one can never create a duplicate.
     *
     * @param  string|null  $exceptUuid  The contact being edited.
     * @return array<int, mixed>
     */
    public static function customerNumber(?string $exceptUuid = null): array
    {
        return ['nullable', 'string', 'max:50', function (string $attribute, mixed $value, Closure $fail) use ($exceptUuid): void {
            if (! is_string($value)) {
                return;
            }

            $holder = Contact::withoutGlobalScope('organization')
                ->withTrashed()
                ->where('organization_id', app(CurrentOrganization::class)->id())
                ->whereRaw('lower(customer_number) = lower(?)', [$value])
                ->when($exceptUuid !== null, fn ($query) => $query->where('uuid', '!=', $exceptUuid))
                ->first();

            if ($holder !== null) {
                $fail(__($holder->trashed() ? 'app.customer_number_taken_by_deleted_contact' : 'app.customer_number_taken'));
            }
        }];
    }

    /** @return array<int, mixed> */
    public static function defaultCostCenter(): array
    {
        return CostCenterAssignment::visible()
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
