<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Services\IssuedDocumentPreservation;
use App\Domains\Invoicing\DTOs\InvoicePdfPreview;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceBankAccountResolver;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use App\Domains\Invoicing\Services\SwissQrInvoiceService;
use App\Domains\Invoicing\Support\InvoicePdfStyle;
use App\Domains\Invoicing\Support\SwissQrInvoicePdf;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Support\Facades\DB;
use TCPDF;

class GenerateQrInvoicePdfAction
{
    public function __construct(
        private SwissQrInvoiceService $qrService,
        private InvoicePdfRenderer $pdfRenderer,
        private InvoiceBankAccountResolver $bankAccountResolver,
    ) {}

    /**
     * Generate an invoice PDF with its payment part: a Swiss QR payment
     * slip for CH/LI accounts in CHF/EUR, otherwise bank transfer details
     * (with an EPC QR code for SEPA EUR transfers).
     *
     * Returns raw PDF binary string. Issued (non-draft) invoices are archived
     * as issued documents, and a missing QR reference is saved on the invoice.
     */
    public function execute(Invoice $invoice, Organization $organization, string $language = 'en'): string
    {
        if ($this->bankAccountResolver->awaitsPaymentDetails($invoice)) {
            // An invoice can be posted before bank setup. Freeze the first usable
            // details atomically with its first PDF, including concurrent downloads.
            return DB::transaction(function () use ($invoice, $organization, $language): string {
                $current = Invoice::query()->where('organization_id', $organization->id)
                    ->where('status', '!=', InvoiceStatus::Draft)
                    ->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

                if ($this->bankAccountResolver->awaitsPaymentDetails($current)) {
                    $current->update($this->bankAccountResolver->attributesForIssue($current));
                }

                return $this->renderAndPreserve($current, $organization, $language);
            });
        }

        return $this->renderAndPreserve($invoice, $organization, $language);
    }

    private function renderAndPreserve(Invoice $invoice, Organization $organization, string $language): string
    {
        $bytes = $this->render($invoice, $organization, $language, persist: true);
        if ($invoice->status !== InvoiceStatus::Draft) {
            app(IssuedDocumentPreservation::class)
                ->store($invoice, 'invoice_pdf', $bytes, $invoice->issue_date->toDateString());
        }

        return $bytes;
    }

    /**
     * Render the invoice for the settings preview without any side effect:
     * nothing is archived and a missing QR reference is only generated in
     * memory. Also reports header elements that overlap on the page.
     */
    public function preview(Invoice $invoice, Organization $organization, string $language = 'en'): InvoicePdfPreview
    {
        $bytes = $this->render($invoice, $organization, $language, persist: false);

        return new InvoicePdfPreview($bytes, $this->pdfRenderer->headerOverlaps());
    }

    private function render(Invoice $invoice, Organization $organization, string $language, bool $persist): string
    {
        $invoice->loadMissing(['customer', 'lines.vatRate']);

        $tcpdf = new SwissQrInvoicePdf('P', 'mm', 'A4', true, 'UTF-8');
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->SetMargins(InvoicePdfStyle::MARGIN_LEFT, InvoicePdfStyle::MARGIN_TOP, InvoicePdfStyle::MARGIN_RIGHT);
        $bottomMargin = $organization->invoice_pdf_template === InvoicePdfTemplate::Letter
            ? InvoicePdfStyle::LETTER_FOOTER_HEIGHT + 3
            : InvoicePdfStyle::CONTENT_BOTTOM_MARGIN;
        $tcpdf->SetAutoPageBreak(true, $bottomMargin);
        $tcpdf->AddPage();
        $tcpdf->SetFillColor(255, 255, 255);
        $tcpdf->Rect(0, 0, $tcpdf->getPageWidth(), $tcpdf->getPageHeight(), 'F');

        // --- INVOICE CONTENT ---
        $this->pdfRenderer->setLocale($language);
        $this->pdfRenderer->renderFoldMarks($tcpdf);
        $this->pdfRenderer->renderInvoiceHeader($tcpdf, $invoice, $organization);
        $this->pdfRenderer->renderLineItems($tcpdf, $invoice);
        $this->pdfRenderer->renderTotals($tcpdf, $invoice, $organization);
        $paymentDetails = $this->bankAccountResolver->paymentDetails($invoice, $organization);
        if ($persist && $paymentDetails['iban'] === '') {
            throw new QrBillValidationException([__('app.qr_iban_required')]);
        }
        $paymentSlip = InvoicePaymentSlip::from($paymentDetails['slip']);
        if ($paymentSlip === InvoicePaymentSlip::BankTransfer) {
            $this->pdfRenderer->renderBankTransferDetails(
                $tcpdf,
                $invoice,
                $organization,
                $paymentDetails['iban'],
                $paymentDetails['bic'],
                $paymentDetails['bank_name'],
            );
        }

        $contentPages = $tcpdf->getNumPages();
        $tcpdf->SetAutoPageBreak(false);
        if ($paymentSlip === InvoicePaymentSlip::SwissQrBill) {
            $this->appendSwissQrPaymentPart($tcpdf, $invoice, $organization, $language, $persist);
        }
        // The QR payment page is counted in the total but carries no footer.
        $this->renderFooters($tcpdf, $organization, $contentPages, $paymentDetails);

        return $tcpdf->Output('', 'S');
    }

    private function appendSwissQrPaymentPart(SwissQrInvoicePdf $tcpdf, Invoice $invoice, Organization $organization, string $language, bool $persist): void
    {
        $violations = $this->qrService->validate($invoice, $organization, $persist);
        if ($violations !== []) {
            throw new QrBillValidationException($violations);
        }

        $qrBill = $this->qrService->buildQrBill($invoice, $organization, $persist);
        $langMap = ['en' => 'en', 'de' => 'de', 'fr' => 'fr', 'it' => 'it', 'rm' => 'de'];
        $qrLang = $langMap[$language] ?? 'en';

        // Place the QR payment slip and receipt on a dedicated final page.
        $tcpdf->AddPage();
        $tcpdf->SetFillColor(255, 255, 255);
        $tcpdf->Rect(0, 0, $tcpdf->getPageWidth(), $tcpdf->getPageHeight(), 'F');

        $tcpdf->drawPaymentPart($qrBill, $qrLang);
    }

    /** @param array{iban: string, bic: string|null, bank_name: string|null} $paymentDetails */
    private function renderFooters(TCPDF $tcpdf, Organization $organization, int $contentPages, array $paymentDetails): void
    {
        $currentPage = $tcpdf->getPage();
        $totalPages = $tcpdf->getNumPages();
        for ($page = 1; $page <= $contentPages; $page++) {
            $tcpdf->setPage($page);
            $this->pdfRenderer->renderFooter($tcpdf, $organization, $page, $totalPages, $paymentDetails);
        }
        $tcpdf->setPage($currentPage);
    }
}
