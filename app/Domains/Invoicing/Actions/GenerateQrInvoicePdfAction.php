<?php

namespace App\Domains\Invoicing\Actions;

use App\Domains\Accounting\Services\IssuedDocumentPreservation;
use App\Domains\Invoicing\Enums\InvoicePaymentSlip;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceBankAccountResolver;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use App\Domains\Invoicing\Services\SwissQrInvoiceService;
use App\Domains\Invoicing\Support\InvoicePdfStyle;
use App\Domains\Organizations\Models\Organization;
use LogicException;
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

        $paymentDetails = $this->bankAccountResolver->paymentDetails($invoice, $organization);
        $paymentSlip = InvoicePaymentSlip::from($paymentDetails['slip']);
        switch ($paymentSlip) {
            case InvoicePaymentSlip::BankTransfer:
                $this->pdfRenderer->renderBankTransferDetails(
                    $tcpdf,
                    $invoice,
                    $organization,
                    $paymentDetails['iban'],
                    $paymentDetails['bic'],
                    $paymentDetails['bank_name'],
                );
                $this->renderFooterOnEveryPage($tcpdf);
                break;
            case InvoicePaymentSlip::SwissQrBill:
                $this->pdfRenderer->renderFooter($tcpdf);
                $this->appendSwissQrPaymentPart($tcpdf, $invoice, $organization, $language);
                break;
            default:
                /** @var never $paymentSlip */
                throw new LogicException('Unhandled invoice payment slip.');
        }

        $bytes = $tcpdf->Output('', 'S');
        if ($invoice->status !== InvoiceStatus::Draft) {
            app(IssuedDocumentPreservation::class)
                ->store($invoice, 'invoice_pdf', $bytes, $invoice->issue_date->toDateString());
        }

        return $bytes;
    }

    private function renderFooterOnEveryPage(TCPDF $tcpdf): void
    {
        $lastPage = $tcpdf->getNumPages();
        for ($page = 1; $page <= $lastPage; $page++) {
            $tcpdf->setPage($page);
            $this->pdfRenderer->renderFooter($tcpdf);
        }
    }

    private function appendSwissQrPaymentPart(TCPDF $tcpdf, Invoice $invoice, Organization $organization, string $language): void
    {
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
    }
}
