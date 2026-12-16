<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Services\ArchiveAccessLog;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\UnverifiedInvoiceRecipientException;
use App\Domains\Invoicing\Models\Invoice;
use Illuminate\Support\Facades\DB;

class RefreshInvoiceCustomerSnapshotAction
{
    public function execute(Invoice $invoice, ?string $expectedEmail = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $expectedEmail): Invoice {
            $storedInvoice = Invoice::withoutGlobalScope('organization')
                ->where('organization_id', $invoice->organization_id)
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            if ($storedInvoice->archived_at !== null) {
                throw new InvalidInvoiceStateException(__('app.invoice_customer_snapshot_archived'));
            }

            $customer = Contact::withoutGlobalScope('organization')
                ->where('organization_id', $storedInvoice->organization_id)
                ->findOrFail($storedInvoice->customer_id);

            ($storedInvoice->tax_treatment ?? InvoiceTaxTreatment::Standard)->validateCustomer($customer);

            $recipientChanged = $storedInvoice->status !== InvoiceStatus::Draft
                && (string) ($storedInvoice->customer_snapshot['email'] ?? '') !== (string) $customer->email;
            if (($recipientChanged || $expectedEmail !== null) && (string) $customer->email !== $expectedEmail) {
                throw new UnverifiedInvoiceRecipientException;
            }

            $snapshot = $customer->toInvoiceSnapshot();
            // Timestamps may have second precision. A contact change in the
            // same second as preservation must never authorize a new recipient.
            if ($storedInvoice->status !== InvoiceStatus::Draft && $storedInvoice->issued_payment_details === null
                && $storedInvoice->customer_snapshot != $snapshot) {
                app(ArchiveAccessLog::class)->record($storedInvoice->organization_id, null, 'document.legacy_snapshot_refreshed', auth()->user(), [
                    'document_type' => 'invoice_pdf', 'document_id' => $storedInvoice->getKey(),
                ]);
            }
            $storedInvoice->update(['customer_snapshot' => $snapshot]);

            return $storedInvoice;
        });
    }
}
