<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Invoicing\DTOs\InvoicePayloadData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Support\InvoicePdfStyle;
use App\Domains\Organizations\Models\Organization;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Symfony\Component\Intl\Countries;
use TCPDF;

/**
 * Renders invoice content (header, line items, totals) into a TCPDF document.
 *
 * Includes all Swiss legal requirements:
 * - Organization legal name, address, VAT number
 * - Customer name, address, VAT number
 * - Invoice number, date, due date, payment terms
 * - QR reference
 * - Customizable header/footer text from organization settings
 *
 * All labels are localized via the organization's locale.
 */
class InvoicePdfRenderer
{
    private string $locale = 'en';

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;

        return $this;
    }

    private function t(string $key): string
    {
        return trans('app.'.$key, [], $this->locale);
    }

    /**
     * Draw the Swiss letter standard (SN 010130 / DIN 5008) fold and punch
     * marks on the left edge of the page so the sheet can be folded in three
     * for a C5/C6 window envelope, with the recipient address showing through
     * the window.
     *
     * - Top fold mark at 105 mm (first horizontal fold)
     * - Centre punch / hole-punch reference at 148.5 mm
     * - Bottom fold mark at 210 mm (second horizontal fold)
     */
    public function renderFoldMarks(TCPDF $tcpdf): void
    {
        $tcpdf->SetDrawColor(...InvoicePdfStyle::COLOR_GRAY);
        $tcpdf->SetLineWidth(0.1);

        $marks = [
            InvoicePdfStyle::FOLD_MARK_TOP_Y,
            InvoicePdfStyle::PUNCH_MARK_Y,
            InvoicePdfStyle::FOLD_MARK_BOTTOM_Y,
        ];
        foreach ($marks as $y) {
            $tcpdf->Line(
                InvoicePdfStyle::FOLD_MARK_X,
                $y,
                InvoicePdfStyle::FOLD_MARK_X + InvoicePdfStyle::FOLD_MARK_LENGTH,
                $y,
            );
        }

        $tcpdf->SetDrawColor(0, 0, 0);
        $tcpdf->SetLineWidth(0.2);
    }

    public function renderInvoiceHeader(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $template = $organization->invoice_pdf_template ?? InvoicePdfTemplate::Classic;
        switch ($template) {
            case InvoicePdfTemplate::Classic:
                $this->renderClassicHeader($tcpdf, $invoice, $organization);
                break;
            case InvoicePdfTemplate::Letter:
                $this->renderLetterHeader($tcpdf, $invoice, $organization);
                break;
            default:
                /** @var never $template */
                throw new LogicException('Unhandled invoice PDF template.');
        }
    }

    private function renderClassicHeader(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $logoHeight = $this->renderLogo($tcpdf, $organization, InvoicePdfStyle::LOGO_X, InvoicePdfStyle::LOGO_Y);

        // Organization info (top left, sender position on Swiss business letters)
        $tcpdf->SetFont('Helvetica', 'B', 10);
        $organizationY = $logoHeight > 0
            ? InvoicePdfStyle::LOGO_Y + $logoHeight + InvoicePdfStyle::LOGO_GAP
            : InvoicePdfStyle::MARGIN_TOP;
        $tcpdf->SetXY(InvoicePdfStyle::ORGANIZATION_X, $organizationY);
        $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 5, $organization->legal_name ?? $organization->name, 0, 1, 'L');

        $tcpdf->SetFont('Helvetica', '', 8);
        $orgAddress = array_filter([
            $organization->address,
            trim(($organization->postal_code ?? '').' '.($organization->city ?? '')),
            $this->countryName($organization->country ?? 'CH'),
        ]);
        foreach ($orgAddress as $line) {
            $tcpdf->SetX(InvoicePdfStyle::ORGANIZATION_X);
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 4, $line, 0, 1, 'L');
        }
        if ($organization->vat_number) {
            $tcpdf->SetX(InvoicePdfStyle::ORGANIZATION_X);
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 4, $this->t('pdf_vat_number').': '.$organization->vat_number, 0, 1, 'L');
            $tcpdf->SetTextColor(0, 0, 0);
        }

        // Customer info — placed in the right-hand Swiss SN 010130 / DIN 5008
        // address window; the sender remains on the left.
        $this->renderRecipient($tcpdf, $invoice, $organization, InvoicePdfStyle::CUSTOMER_INFO_Y);

        // Invoice title
        $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT, InvoicePdfStyle::INVOICE_TITLE_Y);
        $tcpdf->SetFont('Helvetica', 'B', InvoicePdfStyle::FONT_INVOICE_TITLE);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_ACCENT);
        $invoiceTypeLabel = $invoice->type === InvoiceType::CreditNote
            ? $this->t('pdf_credit_note')
            : $this->t('pdf_invoice');
        $tcpdf->Cell(0, 8, $invoiceTypeLabel.' '.($invoice->number ?? ''), 0, 1);

        // Invoice metadata block
        $tcpdf->SetFont('Helvetica', '', 9);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);

        $metaLines = [];
        $metaLines[] = $this->t('pdf_date').': '.$invoice->issue_date->format('d.m.Y');
        $metaLines[] = $this->t('pdf_due_date').': '.($invoice->due_date?->format('d.m.Y') ?? '');
        if ($invoice->payment_terms) {
            $metaLines[] = $this->t('pdf_payment_terms').': '.$this->paymentTermsLabel($invoice->payment_terms);
        }
        $metaLines[] = $this->t('pdf_currency').': '.($invoice->currency ?? 'CHF');

        $tcpdf->Cell(0, 5, implode('    ', $metaLines), 0, 1);

        foreach (InvoicePayloadData::COMMERCIAL_REFERENCE_FIELDS as $field) {
            $reference = $invoice->getAttribute($field);
            if (is_string($reference) && $reference !== '') {
                $tcpdf->MultiCell(0, 4, $this->t('pdf_'.$field).': '.$reference, 0, 'L');
            }
        }

        if ($invoice->qr_reference) {
            $tcpdf->SetFont('Helvetica', '', 8);
            $tcpdf->Cell(0, 4, $this->t('pdf_reference').': '.$invoice->qr_reference, 0, 1);
        }

        if (($invoice->tax_treatment ?? InvoiceTaxTreatment::Standard) === InvoiceTaxTreatment::ReverseCharge) {
            $tcpdf->SetFont('Helvetica', 'B', 8);
            $tcpdf->Cell(0, 4, $this->t('pdf_reverse_charge'), 0, 1);
        }

        $tcpdf->SetTextColor(0, 0, 0);

        // Customizable header text
        if ($organization->invoice_header_text) {
            $tcpdf->Ln(2);
            $tcpdf->SetFont('Helvetica', '', 8);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4, $organization->invoice_header_text, 0, 'L');
        }

        $tcpdf->Ln(4);
    }

    /**
     * Recipient address in the right-hand window of a C5/C6 envelope.
     */
    private function renderRecipient(TCPDF $tcpdf, Invoice $invoice, Organization $organization, float $y): void
    {
        $customerDetails = $invoice->customerDetailsForDocument();
        if ($customerDetails === null) {
            return;
        }

        $tcpdf->SetXY(InvoicePdfStyle::CUSTOMER_X, $y);
        if (filled($customerDetails['salutation'] ?? null)) {
            $tcpdf->SetFont('Helvetica', '', 9);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, $customerDetails['salutation'], 0, 1, 'L');
            $tcpdf->SetX(InvoicePdfStyle::CUSTOMER_X);
        }
        $tcpdf->SetFont('Helvetica', 'B', 10);
        $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 5, $customerDetails['name'], 0, 1, 'L');

        $tcpdf->SetFont('Helvetica', '', 9);
        $customerAddress = array_filter([
            $customerDetails['address'],
            trim(($customerDetails['postal_code'] ?? '').' '.($customerDetails['city'] ?? '')),
            $this->customerCountryLine($customerDetails, $organization),
        ]);
        foreach ($customerAddress as $line) {
            $tcpdf->SetX(InvoicePdfStyle::CUSTOMER_X);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, $line, 0, 1, 'L');
        }
        if ($customerDetails['vat_number']) {
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->SetX(InvoicePdfStyle::CUSTOMER_X);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, $this->t('pdf_vat_number').': '.$customerDetails['vat_number'], 0, 1, 'L');
            $tcpdf->SetTextColor(0, 0, 0);
        }
    }

    /**
     * Swiss business letter: logo and sender top left, contact details top
     * right, return-address line above the recipient window, place and date,
     * then the title and a two-column details table.
     */
    private function renderLetterHeader(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $senderName = (string) ($organization->legal_name ?? $organization->name);
        $cityLine = trim(($organization->postal_code ?? '').' '.($organization->city ?? ''));

        // Sender (top left, below the logo)
        $logoHeight = $this->renderLogo($tcpdf, $organization, InvoicePdfStyle::LOGO_X, InvoicePdfStyle::LOGO_Y, InvoicePdfStyle::LETTER_LOGO_WIDTH);
        $senderY = $logoHeight > 0
            ? InvoicePdfStyle::LOGO_Y + $logoHeight + InvoicePdfStyle::LOGO_GAP
            : InvoicePdfStyle::MARGIN_TOP;
        $tcpdf->SetXY(InvoicePdfStyle::ORGANIZATION_X, $senderY);
        $tcpdf->SetFont('Helvetica', 'B', 10);
        $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 5, $senderName, 0, 1, 'L');
        $tcpdf->SetFont('Helvetica', '', 8);
        foreach (array_filter([$organization->address, $cityLine]) as $line) {
            $tcpdf->SetX(InvoicePdfStyle::ORGANIZATION_X);
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 4, (string) $line, 0, 1, 'L');
        }

        // Contact details (top right, aligned with the address window)
        $contactLines = array_filter([
            filled($organization->phone) ? $this->t('pdf_phone').' '.$organization->phone : null,
            $organization->contact_email,
            $organization->website,
        ]);
        $tcpdf->SetXY(InvoicePdfStyle::CUSTOMER_X, InvoicePdfStyle::LOGO_Y);
        $tcpdf->SetFont('Helvetica', '', 8);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
        foreach ($contactLines as $line) {
            $tcpdf->SetX(InvoicePdfStyle::CUSTOMER_X);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, (string) $line, 0, 1, 'L');
        }

        // Return-address line, visible in the envelope window
        $returnAddress = implode(' · ', array_filter([$senderName, $organization->address, $cityLine]));
        $tcpdf->SetXY(InvoicePdfStyle::CUSTOMER_X, InvoicePdfStyle::LETTER_RETURN_ADDRESS_Y);
        $tcpdf->SetFont('Helvetica', 'U', 6.5);
        $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 3, $returnAddress, 0, 1, 'L', false, '', 1);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);

        $this->renderRecipient($tcpdf, $invoice, $organization, InvoicePdfStyle::CUSTOMER_INFO_Y);

        // Place and date
        $tcpdf->SetXY(InvoicePdfStyle::CUSTOMER_X, InvoicePdfStyle::LETTER_DATE_Y);
        $tcpdf->SetFont('Helvetica', '', 9);
        $placeAndDate = implode(', ', array_filter([$organization->city, $invoice->issue_date->format('d.m.Y')]));
        $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 5, $placeAndDate, 0, 1, 'L');

        // Title
        $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT, InvoicePdfStyle::INVOICE_TITLE_Y);
        $tcpdf->SetFont('Helvetica', 'B', InvoicePdfStyle::FONT_INVOICE_TITLE);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_ACCENT);
        $invoiceTypeLabel = $invoice->type === InvoiceType::CreditNote
            ? $this->t('pdf_credit_note')
            : $this->t('pdf_invoice');
        $tcpdf->Cell(0, 8, $invoiceTypeLabel.' '.($invoice->number ?? ''), 0, 1);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
        $tcpdf->Ln(1);

        // Details table, two label/value pairs per row
        $details = [
            [$this->t('pdf_invoice_date'), $invoice->issue_date->format('d.m.Y')],
            [$this->t('pdf_due_date'), $invoice->due_date?->format('d.m.Y') ?? ''],
        ];
        if ($invoice->payment_terms) {
            $details[] = [$this->t('pdf_payment_terms'), $this->paymentTermsLabel($invoice->payment_terms)];
        }
        $details[] = [$this->t('pdf_currency'), (string) ($invoice->currency ?? 'CHF')];
        foreach (InvoicePayloadData::COMMERCIAL_REFERENCE_FIELDS as $field) {
            $reference = $invoice->getAttribute($field);
            if (is_string($reference) && $reference !== '') {
                $details[] = [$this->t('pdf_'.$field), $reference];
            }
        }
        if ($invoice->qr_reference) {
            $details[] = [$this->t('pdf_reference'), (string) $invoice->qr_reference];
        }

        $pairWidth = InvoicePdfStyle::COL_TOTAL_WIDTH / 2;
        foreach (array_chunk($details, 2) as $row) {
            $tcpdf->SetX(InvoicePdfStyle::MARGIN_LEFT);
            foreach ($row as $index => [$label, $value]) {
                $tcpdf->SetFont('Helvetica', '', 8);
                $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
                $tcpdf->Cell(InvoicePdfStyle::LETTER_DETAIL_LABEL_WIDTH, 5, $label, 0, 0, 'L');
                $tcpdf->SetFont('Helvetica', 'B', 8);
                $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
                $tcpdf->Cell($pairWidth - InvoicePdfStyle::LETTER_DETAIL_LABEL_WIDTH, 5, $value, 0, $index === count($row) - 1 ? 1 : 0, 'L', false, '', 1);
            }
        }

        if (($invoice->tax_treatment ?? InvoiceTaxTreatment::Standard) === InvoiceTaxTreatment::ReverseCharge) {
            $tcpdf->SetFont('Helvetica', 'B', 8);
            $tcpdf->Cell(0, 5, $this->t('pdf_reverse_charge'), 0, 1);
        }
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);

        if ($organization->invoice_header_text) {
            $tcpdf->Ln(3);
            $tcpdf->SetFont('Helvetica', '', 9);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4.5, $organization->invoice_header_text, 0, 'L');
        }

        $tcpdf->Ln(5);
    }

    /**
     * Draw the organization logo at the given position, scaled to fit
     * LOGO_WIDTH x LOGO_MAX_HEIGHT. Returns the drawn height (0 without logo).
     */
    private function renderLogo(TCPDF $tcpdf, Organization $organization, float $x, float $y, float $maxWidth = InvoicePdfStyle::LOGO_WIDTH): float
    {
        $logoFullPath = $organization->logo_path
            ? Storage::disk('local')->path($organization->logo_path)
            : null;
        if (! $logoFullPath || ! file_exists($logoFullPath)) {
            return 0.0;
        }

        $logoWidth = $maxWidth;
        $imageSize = @getimagesize($logoFullPath);
        if ($imageSize !== false && $imageSize[0] > 0 && $imageSize[1] > 0) {
            $aspectRatio = $imageSize[0] / $imageSize[1];
            $logoHeight = min(InvoicePdfStyle::LOGO_MAX_HEIGHT, $logoWidth / $aspectRatio);
            $logoWidth = $logoHeight * $aspectRatio;
        } else {
            $logoHeight = InvoicePdfStyle::LOGO_MAX_HEIGHT;
        }

        $tcpdf->Image($logoFullPath, $x, $y, $logoWidth, $logoHeight);

        return $logoHeight;
    }

    /**
     * Full country name in the document language ("CH" -> "Schweiz").
     * Unknown codes are returned unchanged.
     */
    public function countryName(string $code): string
    {
        $code = strtoupper(trim($code));
        if ($code === '' || ! Countries::exists($code)) {
            return $code;
        }

        return Countries::getName($code, $this->locale);
    }

    /**
     * Country line of the recipient address. A free-text country name on the
     * contact wins; otherwise the code is spelled out, and it is left out for
     * domestic letters, as is customary for Swiss post.
     *
     * @param  array<string, mixed>  $customerDetails
     */
    private function customerCountryLine(array $customerDetails, Organization $organization): ?string
    {
        if (filled($customerDetails['country_name'] ?? null)) {
            return (string) $customerDetails['country_name'];
        }
        $country = strtoupper((string) ($customerDetails['country'] ?? ''));
        if ($country === '' || $country === strtoupper((string) ($organization->country ?? 'CH'))) {
            return null;
        }

        return $this->countryName($country);
    }

    /**
     * Payment terms are stored as a number of days ("30"); print "30 Tage".
     * Free-text terms from older invoices are printed as they are.
     */
    public function paymentTermsLabel(string $paymentTerms): string
    {
        $paymentTerms = trim($paymentTerms);

        return ctype_digit($paymentTerms)
            ? trans('app.n_days', ['n' => (int) $paymentTerms], $this->locale)
            : $paymentTerms;
    }

    public function renderLineItems(TCPDF $tcpdf, Invoice $invoice): void
    {
        // Table header
        $tcpdf->SetFont('Helvetica', 'B', InvoicePdfStyle::FONT_TABLE_HEADER);
        $tcpdf->SetFillColor(...InvoicePdfStyle::COLOR_FILL);
        $tcpdf->Cell(InvoicePdfStyle::COL_DESCRIPTION, 6, $this->t('pdf_description'), 0, 0, 'L', true);
        $tcpdf->Cell(InvoicePdfStyle::COL_QUANTITY, 6, $this->t('pdf_quantity'), 0, 0, 'R', true);
        $tcpdf->Cell(InvoicePdfStyle::COL_UNIT_PRICE, 6, $this->t('pdf_unit_price'), 0, 0, 'R', true);
        $tcpdf->Cell(InvoicePdfStyle::COL_VAT, 6, $this->t('pdf_vat'), 0, 0, 'R', true);
        $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 6, $this->t('pdf_amount'), 0, 1, 'R', true);

        // Lines
        $tcpdf->SetFont('Helvetica', '', InvoicePdfStyle::FONT_TABLE_ROW);
        foreach ($invoice->lines as $line) {
            if ($line->type === InvoiceLineType::Discount && $line->discount_type === 'percentage') {
                $lineTotal = '-'.$line->amount;
                $qtyLabel = '—';
                $priceLabel = $line->unit_price.'%';
            } elseif ($line->type === InvoiceLineType::Discount) {
                $lineTotal = '-'.Money::multiply2((string) $line->quantity, (string) $line->unit_price);
                $qtyLabel = number_format((float) $line->quantity, 2);
                $priceLabel = number_format((float) $line->unit_price, 2);
            } else {
                $lineTotal = Money::multiply2((string) $line->quantity, (string) $line->unit_price);
                $qtyLabel = number_format((float) $line->quantity, 2);
                $priceLabel = number_format((float) $line->unit_price, 2);
            }
            $vatLabel = $line->vatRate ? ($line->vatRate->rate.'%') : '-';

            $descText = str_replace(["\r\n", "\r"], "\n", (string) $line->description);
            $rowY = $tcpdf->GetY();
            $lineCount = max(1, $tcpdf->getNumLines($descText, InvoicePdfStyle::COL_DESCRIPTION));
            $rowHeight = max(5.0, $lineCount * 4.0);

            $tcpdf->MultiCell(InvoicePdfStyle::COL_DESCRIPTION, 4, $descText, 0, 'L', false, 0);
            $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT + InvoicePdfStyle::COL_DESCRIPTION, $rowY);
            $tcpdf->Cell(InvoicePdfStyle::COL_QUANTITY, $rowHeight, $qtyLabel, 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_UNIT_PRICE, $rowHeight, $priceLabel, 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_VAT, $rowHeight, $vatLabel, 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, $rowHeight, number_format((float) $lineTotal, 2), 0, 1, 'R');
            $tcpdf->SetY($rowY + $rowHeight);
        }

        // Bottom border
        $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH, 0, '', 'T', 1);
    }

    public function renderTotals(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $tcpdf->Ln(2);
        $tcpdf->SetFont('Helvetica', '', InvoicePdfStyle::FONT_TOTALS);

        // Subtotal
        $tcpdf->Cell(InvoicePdfStyle::TOTALS_LABEL_WIDTH, 5, $this->t('pdf_subtotal'), 0, 0, 'R');
        $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 5, number_format((float) $invoice->subtotal, 2), 0, 1, 'R');

        // VAT
        if ((float) $invoice->vat_amount > 0) {
            $tcpdf->Cell(InvoicePdfStyle::TOTALS_LABEL_WIDTH, 5, $this->t('pdf_vat_total'), 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 5, number_format((float) $invoice->vat_amount, 2), 0, 1, 'R');
        }

        // Total
        $tcpdf->SetFont('Helvetica', 'B', InvoicePdfStyle::FONT_TOTALS_GRAND);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_ACCENT);
        $tcpdf->Cell(InvoicePdfStyle::TOTALS_LABEL_WIDTH, 7, $this->t('pdf_total').' '.($invoice->currency ?? 'CHF'), 0, 0, 'R');
        $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 7, number_format((float) $invoice->total, 2), 0, 1, 'R');
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);

        // Notes
        if ($invoice->notes) {
            $tcpdf->Ln(8);
            $tcpdf->SetFont('Helvetica', '', 8);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4, $invoice->notes, 0, 'L');
            $tcpdf->SetTextColor(0, 0, 0);
        }

        // Customizable footer text
        if ($organization->invoice_footer_text) {
            $tcpdf->Ln(4);
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 3.5, $organization->invoice_footer_text, 0, 'L');
            $tcpdf->SetTextColor(0, 0, 0);
        }
    }

    /**
     * Draw the page footer. The page numbers are passed in rather than taken
     * from TCPDF's {pnb}/{nb} aliases, which TCPDF 7 only substitutes in its
     * own Footer() and would otherwise be printed literally.
     *
     * The letter template also prints sender, contact, bank and VAT details;
     * $bankAccount is the account the invoice is paid to.
     */
    public function renderFooter(TCPDF $tcpdf, Organization $organization, int $page, int $totalPages, ?BankAccount $bankAccount = null): void
    {
        $template = $organization->invoice_pdf_template ?? InvoicePdfTemplate::Classic;
        switch ($template) {
            case InvoicePdfTemplate::Classic:
                $this->renderClassicFooter($tcpdf, $organization, $page, $totalPages);
                break;
            case InvoicePdfTemplate::Letter:
                $this->renderLetterFooter($tcpdf, $organization, $page, $totalPages, $bankAccount);
                break;
            default:
                /** @var never $template */
                throw new LogicException('Unhandled invoice PDF template.');
        }
    }

    private function renderClassicFooter(TCPDF $tcpdf, Organization $organization, int $page, int $totalPages): void
    {
        $footerY = $tcpdf->getPageHeight() - 12;

        $tcpdf->SetDrawColor(...InvoicePdfStyle::COLOR_RULE);
        $tcpdf->SetLineWidth(0.2);
        $tcpdf->Line(
            InvoicePdfStyle::MARGIN_LEFT,
            $footerY - 2,
            $tcpdf->getPageWidth() - InvoicePdfStyle::MARGIN_RIGHT,
            $footerY - 2,
        );
        $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT, $footerY);
        $tcpdf->SetFont('Helvetica', '', 7);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_LIGHT);
        $tcpdf->Cell(70, 4, $this->brandingCredit($organization), 0, 0, 'L');
        $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH - 70, 4, $page.'/'.$totalPages, 0, 1, 'R');
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
        $tcpdf->SetLineWidth(0.2);
    }

    private function renderLetterFooter(TCPDF $tcpdf, Organization $organization, int $page, int $totalPages, ?BankAccount $bankAccount): void
    {
        $ruleY = $tcpdf->getPageHeight() - InvoicePdfStyle::LETTER_FOOTER_HEIGHT;
        $tcpdf->SetDrawColor(...InvoicePdfStyle::COLOR_RULE);
        $tcpdf->SetLineWidth(0.2);
        $tcpdf->Line(InvoicePdfStyle::MARGIN_LEFT, $ruleY, $tcpdf->getPageWidth() - InvoicePdfStyle::MARGIN_RIGHT, $ruleY);

        $iban = (string) ($bankAccount?->iban ?: $bankAccount?->qr_iban ?: '');
        $columns = [
            array_filter([
                (string) ($organization->legal_name ?? $organization->name),
                $organization->address,
                trim(($organization->postal_code ?? '').' '.($organization->city ?? '')),
            ]),
            array_filter([
                filled($organization->phone) ? $this->t('pdf_phone').' '.$organization->phone : null,
                $organization->contact_email,
                $organization->website,
            ]),
            array_filter([
                $bankAccount?->bank_name,
                $iban !== '' ? 'IBAN '.trim(chunk_split(strtoupper($iban), 4, ' ')) : null,
                filled($bankAccount?->bic) ? 'BIC '.strtoupper((string) $bankAccount->bic) : null,
                filled($organization->vat_number) ? $this->t('pdf_vat_number').' '.$organization->vat_number : null,
            ]),
        ];

        $columnWidth = InvoicePdfStyle::COL_TOTAL_WIDTH / count($columns);
        $tcpdf->SetFont('Helvetica', '', 7);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
        foreach ($columns as $index => $lines) {
            $x = InvoicePdfStyle::MARGIN_LEFT + $index * $columnWidth;
            $y = $ruleY + 2;
            foreach ($lines as $line) {
                $tcpdf->SetXY($x, $y);
                $tcpdf->Cell($columnWidth - 2, 3.2, (string) $line, 0, 0, 'L', false, '', 1);
                $y += 3.2;
            }
        }

        $bottomY = $tcpdf->getPageHeight() - 8;
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_LIGHT);
        $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT, $bottomY);
        $tcpdf->Cell(90, 3.5, $this->brandingCredit($organization), 0, 0, 'L');
        $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH - 90, 3.5, $this->t('pdf_page').' '.$page.'/'.$totalPages, 0, 1, 'R');
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
    }

    private function brandingCredit(Organization $organization): string
    {
        return $organization->invoice_show_branding ? '© '.now()->year.' Gäld' : '';
    }
}
