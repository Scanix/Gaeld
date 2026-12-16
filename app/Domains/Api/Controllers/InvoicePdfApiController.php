<?php

namespace App\Domains\Api\Controllers;

use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoicePdfDelivery;
use App\Domains\Invoicing\Support\QrBillValidationMessageFormatter;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;

class InvoicePdfApiController extends Controller
{
    /**
     * Download an invoice PDF with its payment part: a Swiss QR payment slip,
     * or bank transfer details for accounts outside Switzerland/Liechtenstein.
     *
     * @response 409 scenario="Unverified historical invoice" {"code":"invoice_pdf_review_required","message":"Review the preserved invoice before reprinting."}
     */
    public function __invoke(
        Invoice $invoice,
        InvoicePdfDelivery $action,
        CurrentOrganization $currentOrganization,
        QrBillValidationMessageFormatter $messageFormatter,
    ): HttpResponse|JsonResponse {
        $this->authorize('view', $invoice);

        $organization = $currentOrganization->get();

        $locale = $organization->locale ?? app()->getLocale();

        try {
            $pdf = $action->execute($invoice, $organization, $locale);
        } catch (InvalidInvoiceStateException $error) {
            $conflict = $error->getCode() === 409;

            return response()->json([
                'message' => $error->getMessage(),
                'code' => $conflict ? 'invoice_pdf_review_required' : 'qr_iban_required',
            ], $conflict ? 409 : 422);
        } catch (QrBillValidationException $exception) {
            return response()->json([
                'message' => $messageFormatter->format($exception->violations),
                'code' => 'qr_bill_invalid',
            ], 422);
        }

        $filename = 'invoice-'.Str::slug((string) ($invoice->number ?? $invoice->id)).'.pdf';

        return new HttpResponse($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
