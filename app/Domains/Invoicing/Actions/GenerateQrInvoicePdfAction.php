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
use App\Domains\Organizations\Models\Organization;
use Illuminate\Support\Facades\File;
use Sprain\SwissQrBill\PaymentPart\Output\DisplayOptions;
use Sprain\SwissQrBill\PaymentPart\Output\TcPdfOutput\TcPdfOutput;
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

        $tcpdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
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

    private function appendSwissQrPaymentPart(TCPDF $tcpdf, Invoice $invoice, Organization $organization, string $language, bool $persist): void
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

        $output = new TcPdfOutput($qrBill, $qrLang, $tcpdf);
        $displayOptions = (new DisplayOptions)->setPrintable(false);
        $output->setDisplayOptions($displayOptions)->getPaymentPart();

        // TCPDF omits the embedded PNG in the vendor's SVG. The 46 mm vector code
        // starts at (67, 209.5) mm on the A4 payment part. SIX §6.4.2 requires
        // the original black-and-white emblem to measure exactly 7 mm in print.
        $crossSize = 7;
        $inset = (46 - $crossSize) / 2;
        $cross = File::get(base_path('vendor/sprain/swiss-qr-bill/assets/swiss-cross.optimized.png'));
        $tcpdf->Image('@'.$cross, 67 + $inset, 209.5 + $inset, $crossSize, $crossSize, 'PNG');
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
