<?php

namespace App\Domains\Invoicing\Models;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\SupportingDocumentPreservation;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Organizations\Models\Organization;
use App\Support\Money;
use App\Support\Traits\Auditable;
use App\Support\Traits\BelongsToOrganization;
use Database\Factories\Domains\Invoicing\Models\InvoiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Laravel\Scout\Searchable;

/**
 * Sales invoice (or credit note) issued to a customer.
 *
 * Tracks status lifecycle (draft → sent → paid / overdue / cancelled),
 * Swiss QR payment data, reminder history, and links to the accounting
 * journal entry created on posting.
 *
 * @property string|null $external_source
 * @property string|null $external_id
 * @property string $id
 * @property string|null $number
 * @property InvoiceStatus $status
 * @property InvoiceTaxTreatment $tax_treatment
 * @property InvoiceType $type
 * @property array{name: string, customer_number?: string, email: string|null, address: string|null, postal_code: string|null, city: string|null, country: string, country_name?: string|null, salutation?: string|null, vat_number: string|null}|null $customer_snapshot
 * @property Carbon $issue_date
 * @property Carbon|null $due_date
 * @property string $subtotal
 * @property string $vat_amount
 * @property string $total
 * @property string $currency
 * @property string|null $notes
 * @property string|null $payment_terms
 * @property string|null $customer_reference
 * @property string|null $purchase_order_reference
 * @property string|null $delivery_reference
 * @property string|null $qr_reference
 * @property string|null $qr_type
 * @property string|null $qr_iban
 * @property int|null $bank_account_id
 * @property array{slip: string, iban: string, bic: string|null, bank_name: string|null}|null $issued_payment_details
 * @property string|null $justificatif_path
 * @property int $reminder_count
 * @property Carbon|null $last_reminded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Contact|null $customer
 * @property-read Organization $organization
 * @property-read BankAccount|null $bankAccount
 * @property-read Collection<int, InvoiceLine> $lines
 * @property-read Collection<int, InvoicePayment> $payments
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUuids, Searchable, SoftDeletes;

    /**
     * Always eager-load the customer + organization to avoid N+1 in lists
     * (invoice cards/tables in the dashboard always render the customer name).
     *
     * @var list<string>
     */
    protected $with = ['customer'];

    protected $attributes = [
        'tax_treatment' => InvoiceTaxTreatment::Standard->value,
    ];

    protected $fillable = [
        'external_source',
        'external_id',
        'organization_id',
        'customer_id',
        'customer_snapshot',
        'journal_entry_id',
        'number',
        'status',
        'tax_treatment',
        'type',
        'related_invoice_id',
        'issue_date',
        'due_date',
        'subtotal',
        'vat_amount',
        'total',
        'currency',
        'notes',
        'payment_terms',
        'customer_reference',
        'purchase_order_reference',
        'delivery_reference',
        'qr_reference',
        'qr_type',
        'qr_iban',
        'bank_account_id',
        'issued_payment_details',
        'justificatif_path',
        'reminder_count',
        'last_reminded_at',
        'archived_at',
    ];

    protected $hidden = ['issued_payment_details'];

    protected static function booted(): void
    {
        static::saved(function (self $invoice): void {
            if ($invoice->wasChanged('justificatif_path') || $invoice->wasRecentlyCreated) {
                app(SupportingDocumentPreservation::class)->preserve($invoice, 'justificatif_path', 'supporting_invoice');
            }
        });
        static::updating(function (self $invoice): void {
            if ($invoice->isDirty('justificatif_path')) {
                app(SupportingDocumentPreservation::class)->preserve($invoice, 'justificatif_path', 'supporting_invoice', true);
            }
        });
        static::deleting(fn (self $invoice) => app(SupportingDocumentPreservation::class)->preserve($invoice, 'justificatif_path', 'supporting_invoice', true));
    }

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'status' => InvoiceStatus::class,
            'tax_treatment' => InvoiceTaxTreatment::class,
            'type' => InvoiceType::class,
            'customer_snapshot' => 'array',
            'issued_payment_details' => 'array',
            'reminder_count' => 'integer',
            'last_reminded_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    // STATUS_* constants removed — use InvoiceStatus enum: InvoiceStatus::Draft, ::Sent, ::Paid, ::Overdue, ::Cancelled

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return array{name: string, customer_number?: string, email: string|null, address: string|null, postal_code: string|null, city: string|null, country: string, country_name?: string|null, salutation?: string|null, vat_number: string|null}|null
     */
    public function customerDetailsForDocument(): ?array
    {
        return $this->customer_snapshot ?? $this->customer?->toInvoiceSnapshot();
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withoutGlobalScope('organization');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Active settlements (cancelled accounting offsets are excluded so they
     * never count towards the amount paid).
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->whereNull('cancelled_at');
    }

    /** @return BelongsTo<self, $this> */
    public function relatedInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_invoice_id');
    }

    /** @return HasMany<self, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'related_invoice_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOfType(Builder $query, InvoiceType $type): Builder
    {
        return $query->where('type', $type->value);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [InvoiceStatus::Sent, InvoiceStatus::Overdue]);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeByAmountRange(Builder $query, string $amount, string $tolerance): Builder
    {
        return $query->whereBetween('total', [
            Money::subtract($amount, $tolerance),
            Money::add($amount, $tolerance),
        ]);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereIn('status', [InvoiceStatus::Sent, InvoiceStatus::Overdue])
            ->where('due_date', '<', now()->toDateString());
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, [InvoiceStatus::Sent, InvoiceStatus::Overdue], true)
            && $this->due_date !== null
            && $this->due_date->isBefore(now()->startOfDay());
    }

    public function amountPaid(): string
    {
        if (isset($this->attributes['payments_sum_amount'])) {
            return (string) $this->attributes['payments_sum_amount'];
        }

        return (string) $this->payments()->sum('amount');
    }

    public function amountDue(): string
    {
        return Money::subtract((string) $this->total, $this->amountPaid());
    }

    public function isFullyPaid(): bool
    {
        return Money::compare($this->amountDue(), '0') <= 0;
    }

    // ──────────────────────────────────────────────────────────────
    //  Scout
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'number' => $this->number ?? '',
            'status' => $this->status->value,
            'customer_name' => $this->customer?->name ?? '',
            'total' => (float) $this->total,
            'currency' => $this->currency,
        ];
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->trashed();
    }

    public function recalculate(): void
    {
        $totals = $this->lines()->reorder()
            ->selectRaw("SUM(CASE WHEN type = 'discount' THEN -amount ELSE amount END) as total_amount")
            ->selectRaw("SUM(CASE WHEN type = 'discount' THEN -vat_amount ELSE vat_amount END) as total_vat")
            ->first();

        $this->subtotal = $totals->total_amount ?? '0';
        $this->vat_amount = $totals->total_vat ?? '0';
        $this->total = Money::add($this->subtotal, $this->vat_amount);
        $this->save();
    }
}
