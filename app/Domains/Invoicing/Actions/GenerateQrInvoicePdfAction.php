<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Services\IssuedDocumentPreservation;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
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
    ) {}

    /**
     * Generate a PDF invoice with Swiss QR payment slip.
     *
     * Returns raw PDF binary string.
     */
    public function execute(Invoice $invoice, Organization $organization, string $language = 'en'): string
    {
        $invoice->loadMissing(['customer', 'lines.vatRate']);

        $tcpdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->SetMargins(InvoicePdfStyle::MARGIN_LEFT, InvoicePdfStyle::MARGIN_TOP, InvoicePdfStyle::MARGIN_RIGHT);
        $tcpdf->SetAutoPageBreak(false);
        $tcpdf->AddPage();
        $tcpdf->SetFillColor(255, 255, 255);
        $tcpdf->Rect(0, 0, $tcpdf->getPageWidth(), $tcpdf->getPageHeight(), 'F');

        // --- INVOICE CONTENT ---
        $this->pdfRenderer->setLocale($language);
        $this->pdfRenderer->renderFoldMarks($tcpdf);
        $this->pdfRenderer->renderInvoiceHeader($tcpdf, $invoice, $organization);
        $this->pdfRenderer->renderLineItems($tcpdf, $invoice);
        $this->pdfRenderer->renderTotals($tcpdf, $invoice, $organization);
        $this->pdfRenderer->renderFooter($tcpdf);

        // --- QR PAYMENT SLIP (bottom of page) ---
        $violations = $this->qrService->validate($invoice, $organization);
        if ($violations !== []) {
            throw new QrBillValidationException($violations);
        }

        $qrBill = $this->qrService->buildQrBill($invoice, $organization);
        $langMap = ['en' => 'en', 'de' => 'de', 'fr' => 'fr', 'it' => 'it', 'rm' => 'de'];
        $qrLang = $langMap[$language] ?? 'en';

        // Place the QR payment slip + receipt on a dedicated second page.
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

        $bytes = $tcpdf->Output('', 'S');
        if ($invoice->status !== InvoiceStatus::Draft) {
            app(IssuedDocumentPreservation::class)
                ->store($invoice, 'invoice_pdf', $bytes, $invoice->issue_date->toDateString());
        }

        return $bytes;
    }
}
