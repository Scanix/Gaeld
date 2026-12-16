<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Models\ArchiveAccessEvent;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\UnverifiedInvoiceRecipientException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

/** Reuse unambiguous evidence when the original payment details predate snapshots. */
final class InvoicePdfDelivery
{
    public function __construct(
        private GenerateQrInvoicePdfAction $generator,
        private InvoiceBankAccountResolver $accounts,
    ) {}

    public function execute(Invoice $invoice, Organization $organization, string $locale, ?string $recipient = null): string
    {
        if ($invoice->organization_id !== $organization->id) {
            $this->refuse();
        }
        if ($invoice->status === InvoiceStatus::Draft || $invoice->issued_payment_details !== null) {
            return $this->generate($invoice, $organization, $locale, $recipient);
        }

        // Read the preserved version under the same invoice lock as reversion and reissue.
        return DB::transaction(function () use ($invoice, $organization, $recipient): string {
            $issued = Invoice::query()->where('organization_id', $organization->id)
                ->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            if ($issued->status === InvoiceStatus::Draft || $issued->issued_payment_details !== null
                || $issued->status !== $invoice->status || $issued->customer_id !== $invoice->customer_id
                || $issued->number !== $invoice->number || blank($issued->number)) {
                $this->refuse();
            }

            $records = IssuedDocumentFile::query()->where('organization_id', $organization->id)
                ->where('document_type', 'invoice_pdf')->where('document_id', $issued->getKey())
                ->limit(2)->get();
            $events = ArchiveAccessEvent::query()->where('organization_id', $organization->id)
                ->where('action', 'document.version_preserved')->where('metadata->document_type', 'invoice_pdf')
                ->where('metadata->document_id', (string) $issued->getKey())->limit(2)->get();

            // Never turn a reconstruction into an original. Sent also covers
            // posting without delivery, so the current contact alone is insufficient.
            if ($recipient !== null && ($issued->customer_snapshot['email'] ?? null) !== $recipient) {
                throw new UnverifiedInvoiceRecipientException;
            }

            $record = $records->first();
            $receipt = $events->first()?->getAttribute('metadata');
            if ($records->count() !== 1 || $events->count() !== 1 || $record === null
                || ! is_array($receipt) || $record->version !== 1
                || ($receipt['evidence_id'] ?? null) !== $record->getKey()
                || ($receipt['sha256'] ?? null) !== $record->checksum_sha256
                || $issued->updated_at === null || $issued->updated_at->gt($record->created_at)
                || $issued->lines()->where('updated_at', '>', $record->created_at)->exists()
                || ArchiveAccessEvent::query()->where('organization_id', $organization->id)
                    ->where('action', 'document.legacy_snapshot_refreshed')
                    ->where('metadata->document_id', (string) $issued->getKey())->exists()) {
                $this->refuse();
            }

            $path = 'archives/issued/'.$organization->id.'/invoice_pdf/'.$issued->getKey().'/'.$record->getKey().'.pdf';
            if ($record->storage_path !== $path) {
                $this->refuse();
            }
            try {
                $bytes = Storage::disk('local')->get($path);
            } catch (UnableToReadFile) {
                $this->refuse();
            }

            if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF-')
                || ! hash_equals($record->checksum_sha256, hash('sha256', $bytes))) {
                $this->refuse();
            }

            return $bytes;
        });
    }

    private function generate(Invoice $invoice, Organization $organization, string $locale, ?string $recipient): string
    {
        if ($recipient === null && $this->accounts->paymentIban($invoice, $organization) === '') {
            throw new InvalidInvoiceStateException(__('app.qr_iban_required'), 422);
        }

        return $this->generator->execute($invoice, $organization, $locale);
    }

    private function refuse(): never
    {
        throw new InvalidInvoiceStateException(__('app.invoice_pdf_review_required'), 409);
    }
}
