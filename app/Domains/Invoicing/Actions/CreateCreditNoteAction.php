<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Creates a credit note linked to an existing invoice.
 */
class CreateCreditNoteAction
{
    public function __construct(
        private InvoiceNumberGenerator $numberGenerator,
    ) {}

    public function execute(Invoice $invoice): Invoice
    {
        if ($invoice->status === InvoiceStatus::Draft) {
            throw new InvalidInvoiceStateException('Cannot create a credit note from a draft invoice.');
        }

        return DB::transaction(function () use ($invoice) {
            $invoice->load('lines');

            $creditNote = Invoice::create([
                'organization_id' => $invoice->organization_id,
                'customer_id' => $invoice->customer_id,
                'number' => $this->numberGenerator->next($invoice->organization_id, 'CN'),
                'status' => InvoiceStatus::Draft,
                'type' => InvoiceType::CreditNote,
                'related_invoice_id' => $invoice->id,
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'currency' => $invoice->currency,
                'tax_treatment' => $invoice->tax_treatment,
                'notes' => "Credit note for invoice {$invoice->number}",
                'payment_terms' => $invoice->payment_terms,
                'bank_account_id' => $invoice->bank_account_id,
                'subtotal' => 0,
                'vat_amount' => 0,
                'total' => 0,
            ]);

            foreach ($invoice->lines as $line) {
                // Reverse the amounts posted at issue time, even if a VAT rate has since changed.
                $percentage = $line->type === InvoiceLineType::Discount && $line->discount_type === 'percentage';
                $creditNote->lines()->make([
                    'type' => $line->type,
                    'discount_type' => $line->discount_type,
                    'description' => __('app.credit_note_line_prefix', ['description' => $line->description]),
                    'quantity' => $line->quantity,
                    'unit_price' => $percentage ? $line->unit_price : Money::negate($line->unit_price),
                    'discount_percent' => $line->discount_percent,
                    'unit' => $line->unit,
                    'amount' => Money::negate($line->amount),
                    'vat_rate_id' => $line->vat_rate_id,
                    'vat_amount' => Money::negate($line->vat_amount ?? '0'),
                    'sort_order' => $line->sort_order,
                    'cost_center_id' => $line->cost_center_id,
                ])->forceFill(['issued_cost_center_id' => $line->issued_cost_center_id])->save();
            }

            $creditNote->recalculate();

            return $creditNote->load('lines');
        });
    }
}
