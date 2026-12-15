<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Services\WebhookService;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use App\Domains\Invoicing\Support\InvoiceDueDate;
use App\Domains\Invoicing\Support\InvoiceLineCostCenters;
use Illuminate\Support\Facades\DB;

/**
 * Creates a new draft invoice by duplicating an existing one.
 */
class DuplicateInvoiceAction
{
    public function __construct(
        private WebhookService $webhooks,
        private SyncInvoiceLinesAction $syncInvoiceLines,
        private InvoiceNumberGenerator $numberGenerator,
    ) {}

    public function execute(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $issueDate = now();
            $newInvoice = Invoice::create([
                'organization_id' => $invoice->organization_id,
                'customer_id' => $invoice->customer_id,
                'customer_snapshot' => $invoice->customer_snapshot,
                'number' => $this->numberGenerator->next($invoice->organization_id),
                'status' => InvoiceStatus::Draft,
                'tax_treatment' => $invoice->tax_treatment ?? InvoiceTaxTreatment::Standard,
                'issue_date' => $issueDate->toDateString(),
                'due_date' => InvoiceDueDate::from($issueDate, $invoice->payment_terms, $invoice->customer, $invoice->organization),
                'currency' => $invoice->currency,
                'notes' => $invoice->notes,
                'payment_terms' => $invoice->payment_terms,
                'bank_account_id' => $invoice->bank_account_id,
                'subtotal' => 0,
                'vat_amount' => 0,
                'total' => 0,
            ]);

            $selected = $invoice->lines->pluck('cost_center_id')->filter()->unique();
            $active = $selected->isNotEmpty() && InvoiceLineCostCenters::allowed($invoice->organization_id, $invoice)
                ? CostCenter::query()->where('organization_id', $invoice->organization_id)
                    ->where('is_active', true)->whereKey($selected->all())->sharedLock()->pluck('id')
                : collect();

            $this->syncInvoiceLines->create($newInvoice, $invoice->lines->map(
                fn ($line) => new InvoiceLineData(
                    description: $line->description,
                    quantity: $line->quantity,
                    unitPrice: $line->unit_price,
                    type: $line->type,
                    discountType: $line->discount_type,
                    vatRateId: $line->vat_rate_id,
                    sortOrder: $line->sort_order,
                    discountPercent: (string) $line->discount_percent,
                    unit: $line->unit?->value,
                    costCenterId: $active->containsStrict($line->cost_center_id) ? (string) $line->cost_center_id : null,
                )
            )->all(), ($invoice->tax_treatment ?? InvoiceTaxTreatment::Standard)->appliesSwissVat());

            $newInvoice->recalculate();

            $this->webhooks->dispatchInvoice($newInvoice, WebhookEvent::InvoiceCreated);

            return $newInvoice->load('lines');
        });
    }
}
