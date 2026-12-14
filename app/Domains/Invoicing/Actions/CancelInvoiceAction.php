<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Services\WebhookService;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceCompensationService;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a sent or overdue invoice and reverses its journal entry.
 */
class CancelInvoiceAction
{
    public function __construct(
        private WebhookService $webhooks,
        private LedgerService $ledgerService,
        private InvoiceCompensationService $compensations,
    ) {}

    public function execute(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice->refreshForUpdate();
            if ($invoice->trashed() || ! $invoice->status->canTransitionTo(InvoiceStatus::Cancelled)) {
                throw new InvalidInvoiceStateException("Cannot cancel an invoice with status: {$invoice->status->value}.");
            }

            // The invoice lock also serializes partial offsets. A cancelled
            // invoice could no longer release the allocated receivable credit.
            if ($this->compensations->hasActiveCompensation($invoice)) {
                throw new InvalidInvoiceStateException(__('app.compensation_cancel_before_invoice'));
            }

            if ($invoice->journal_entry_id) {
                $invoice->loadMissing('journalEntry.lines');
                $reversal = $this->ledgerService->reverseEntry(
                    $invoice->journalEntry,
                    "Cancellation of {$invoice->number}",
                );
                // Post the reversal immediately for invoice cancellation
                $this->ledgerService->postDraft($reversal);
            }

            $invoice->update(['status' => InvoiceStatus::Cancelled]);

            $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoiceCancelled);

            return $invoice->fresh();
        });
    }
}
