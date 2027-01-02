<?php

namespace App\Domains\Contacts\Models;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Enums\ContactType;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use App\Support\Traits\Auditable;
use App\Support\Traits\BelongsToOrganization;
use App\Support\Traits\HasPublicUuid;
use Database\Factories\Domains\Contacts\Models\ContactFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Laravel\Scout\Searchable;

/**
 * Unified contact record: may be a customer, a supplier, or both.
 *
 * @property string|null $external_source
 * @property string|null $external_id
 * @property int $id
 * @property string $uuid
 * @property string $organization_id
 * @property ContactType|null $type
 * @property string $name
 * @property string|null $customer_number
 * @property string|null $salutation
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property string|null $postal_code
 * @property string|null $country
 * @property string|null $country_name
 * @property string|null $vat_number
 * @property string|null $iban
 * @property string|null $bic
 * @property string|null $default_expense_category
 * @property string|null $currency
 * @property string|null $payment_terms
 * @property int|null $default_bank_account_id
 * @property int|null $default_cost_center_id
 * @property array<string, mixed>|null $notes
 * @property string|null $internal_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Organization $organization
 * @property-read BankAccount|null $defaultBankAccount
 * @property-read CostCenter|null $defaultCostCenter
 * @property-read Collection<int, Invoice> $invoices
 * @property-read Collection<int, Expense> $expenses
 * @property-read Collection<int, ContactPerson> $contactPersons
 */
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasPublicUuid, Searchable, SoftDeletes;

    protected $table = 'contacts';

    protected $hidden = ['default_cost_center_id'];

    protected $fillable = [
        'external_source',
        'external_id',
        'uuid',
        'organization_id',
        'type',
        'name',
        'customer_number',
        'salutation',
        'email',
        'phone',
        'address',
        'city',
        'postal_code',
        'country',
        'country_name',
        'vat_number',
        'iban',
        'bic',
        'default_expense_category',
        'currency',
        'payment_terms',
        'default_bank_account_id',
        'default_cost_center_id',
        'notes',
        'internal_notes',
    ];

    protected function casts(): array
    {
        return [
            'default_cost_center_id' => 'integer',
            'notes' => 'array',
            'type' => ContactType::class,
            'iban' => 'encrypted',
        ];
    }

    public function searchableAs(): string
    {
        return 'contacts';
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function defaultBankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'default_bank_account_id')->withoutGlobalScope('organization');
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function defaultCostCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'default_cost_center_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'customer_id');
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'supplier_id');
    }

    /** @return MorphMany<ContactPerson, $this> */
    public function contactPersons(): MorphMany
    {
        return $this->morphMany(ContactPerson::class, 'contactable');
    }

    /**
     * @return array{name: string, customer_number?: string, salutation: string|null, email: string|null, address: string|null, postal_code: string|null, city: string|null, country: string, country_name: string|null, vat_number: string|null}
     */
    public function toInvoiceSnapshot(): array
    {
        return [
            'name' => $this->name,
            // Omitted when unused, so that existing copies still compare equal.
            ...(filled($this->customer_number) ? ['customer_number' => $this->customer_number] : []),
            'salutation' => $this->salutation,
            'email' => $this->email,
            'address' => $this->address,
            'postal_code' => $this->postal_code,
            'city' => $this->city,
            'country' => $this->country ?? 'CH',
            'country_name' => $this->country_name,
            'vat_number' => $this->vat_number,
        ];
    }

    // ──────────────────────────────────────────────────────────────
    //  Scout
    // ──────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'customer_number' => $this->customer_number ?? '',
            'email' => $this->email ?? '',
            'city' => $this->city ?? '',
            'vat_number' => $this->vat_number ?? '',
            'contact_persons' => $this->contactPersons
                ->map(fn (ContactPerson $cp) => $cp->full_name.' '.$cp->email)
                ->implode(' | '),
        ];
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->trashed();
    }
}
