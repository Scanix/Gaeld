<?php

namespace App\Domains\Invoicing\Controllers;

use App\Domains\Accounting\Services\ArchiveAccessLog;
use App\Domains\Invoicing\Actions\RefreshInvoiceCustomerSnapshotAction;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoicePdfDelivery;
use App\Domains\Invoicing\Services\PreservedInvoicePdfs;
use App\Domains\Invoicing\Support\QrBillValidationMessageFormatter;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Organizations\Services\OrganizationDocumentStorageService;
use App\Http\Controllers\Concerns\HandlesFlashErrorResponses;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invoice document operations: PDF generation and justificatif management.
 */
class InvoiceDocumentController extends Controller
{
    use HandlesFlashErrorResponses;

    public function __construct(
        private OrganizationDocumentStorageService $documentStorage,
    ) {}

    public function refreshCustomerSnapshot(Invoice $invoice, Request $request, RefreshInvoiceCustomerSnapshotAction $action): RedirectResponse
    {
        $this->authorize('refreshCustomerSnapshot', $invoice);

        try {
            $validated = $request->validate(['expected_recipient' => ['sometimes', 'nullable', 'string']]);
            $expectedEmail = array_key_exists('expected_recipient', $validated) ? ($validated['expected_recipient'] ?? '') : null;
            $action->execute($invoice, $expectedEmail);
        } catch (InvalidInvoiceStateException $exception) {
            return $this->backWithError($exception);
        } catch (ModelNotFoundException) {
            return $this->backWithError(__('app.invoice_customer_snapshot_contact_missing'));
        } catch (ValidationException $exception) {
            return $this->backWithError(collect($exception->errors())->flatten()->implode(' '));
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', __('app.invoice_customer_snapshot_refreshed'));
    }

    public function removeJustificatif(Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        if ($invoice->justificatif_path) {
            $path = $invoice->justificatif_path;
            $invoice->update(['justificatif_path' => null]);
            $this->documentStorage->delete($invoice->organization, $path);
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', __('app.justificatif_removed'));
    }

    public function downloadJustificatif(Invoice $invoice, Request $request): StreamedResponse|RedirectResponse
    {
        $this->authorize('view', $invoice);

        if (! $invoice->justificatif_path || ! Storage::disk('local')->exists($invoice->justificatif_path)) {
            abort(404);
        }

        $filename = basename($invoice->justificatif_path);
        app(ArchiveAccessLog::class)->record($invoice->organization_id, null, $request->boolean('inline') ? 'document.viewed' : 'document.downloaded', $request->user(), ['type' => 'invoice_supporting_document', 'document_id' => $invoice->id, 'path' => $invoice->justificatif_path]);

        if ($request->boolean('inline')) {
            return Storage::disk('local')->response(
                $invoice->justificatif_path,
                $filename,
            );
        }

        return Storage::disk('local')->download(
            $invoice->justificatif_path,
            $filename,
        );
    }

    public function viewPreservedPdf(
        Request $request,
        Invoice $invoice,
        string $evidence,
        PreservedInvoicePdfs $pdfs,
    ): HttpResponse {
        $this->authorize('view', $invoice);
        $copy = $pdfs->read($invoice, $evidence, $request->user());
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        if ($copy === null) {
            return new HttpResponse(__('app.invoice_preserved_pdf_unverified'), 409, [
                ...$headers, 'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        return new HttpResponse($copy['bytes'], 200, [
            ...$headers,
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preserved-copy-v'.$copy['version'].'.pdf"',
        ]);
    }

    public function downloadQrPdf(
        Invoice $invoice,
        InvoicePdfDelivery $action,
        CurrentOrganization $currentOrg,
        QrBillValidationMessageFormatter $messageFormatter,
    ): HttpResponse|RedirectResponse {
        $this->authorize('view', $invoice);

        $organization = $currentOrg->get();

        $locale = $organization->locale ?? app()->getLocale();

        try {
            $pdf = $action->execute($invoice, $organization, $locale);
        } catch (InvalidInvoiceStateException $error) {
            return $this->backWithError($error);
        } catch (QrBillValidationException $e) {
            return $this->backWithError($messageFormatter->format($e->violations));
        }

        $filename = 'invoice-'.($invoice->number ?? $invoice->id).'.pdf';
        app(ArchiveAccessLog::class)->record($invoice->organization_id, null, 'document.downloaded', request()->user(), ['type' => 'invoice_pdf', 'document_id' => $invoice->id, 'sha256' => hash('sha256', $pdf)]);

        return new HttpResponse($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
