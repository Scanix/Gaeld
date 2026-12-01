<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Invoicing\DTOs\InvoicePayloadData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Support\EpcQrPayload;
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

    private InvoicePdfTemplate $template = InvoicePdfTemplate::Classic;

    private float $textSize = InvoicePdfStyle::FONT_TABLE_ROW;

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
        $this->textSize = $organization->invoice_pdf_layout['text_size'] ?? InvoicePdfStyle::FONT_TABLE_ROW;
        $template = $organization->invoice_pdf_template ?? InvoicePdfTemplate::Classic;
        $this->template = $template;
        switch ($template) {
            case InvoicePdfTemplate::Classic:
                $this->renderClassicHeader($tcpdf, $invoice, $organization);
                break;
            case InvoicePdfTemplate::Letter:
                $this->renderLetterHeader($tcpdf, $invoice, $organization);
                break;
            case InvoicePdfTemplate::Modern:
            case InvoicePdfTemplate::Airy:
            case InvoicePdfTemplate::Soft:
                $this->renderModernHeader($tcpdf, $invoice, $organization);
                break;
            default:
                /** @var never $template */
                throw new LogicException('Unhandled invoice PDF template.');
        }
    }

    private function renderModernHeader(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $layout = $organization->invoice_pdf_layout ?? [];
        $accent = $this->modernAccent();
        $logoX = $layout['logo_x'] ?? InvoicePdfStyle::LOGO_X;
        $logoY = $layout['logo_y'] ?? InvoicePdfStyle::LOGO_Y;
        $this->renderLogo($tcpdf, $organization, $logoX, $logoY, $layout['logo_width'] ?? InvoicePdfStyle::LOGO_WIDTH);

        $tcpdf->SetXY(105, 17);
        $tcpdf->SetFont('Helvetica', 'B', $layout['title_size'] ?? InvoicePdfStyle::FONT_INVOICE_TITLE);
        $tcpdf->SetTextColor(...$accent);
        $title = $invoice->type === InvoiceType::CreditNote ? $this->t('pdf_credit_note') : $this->t('pdf_invoice');
        $tcpdf->Cell(90, 8, $title.' '.($invoice->number ?? ''), 0, 1, 'R', false, '', 1);
        $tcpdf->SetDrawColor(...$accent);
        $tcpdf->Line(15, 39, 195, 39);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);

        $senderX = $layout['sender_x'] ?? InvoicePdfStyle::ORGANIZATION_X;
        $senderY = $layout['sender_y'] ?? InvoicePdfStyle::CUSTOMER_INFO_Y;
        $tcpdf->SetXY($senderX, $senderY);
        $tcpdf->SetFont('Helvetica', 'B', $layout['address_size'] ?? 10);
        if ($layout['show_sender_name'] ?? true) {
            $tcpdf->Cell(85, 5, $organization->legal_name ?? $organization->name, 0, 1, 'L', false, '', 1);
        }
        $tcpdf->SetFont('Helvetica', '', $layout['address_size'] ?? 8);
        $lines = array_filter([
            $organization->address,
            trim(($organization->postal_code ?? '').' '.($organization->city ?? '')),
            $this->countryName($organization->country ?? 'CH'),
            $organization->vat_number ? $this->t('pdf_vat_number').': '.$organization->vat_number : null,
            ($layout['show_contact'] ?? true) ? $organization->phone : null,
            ($layout['show_contact'] ?? true) ? $organization->contact_email : null,
            ($layout['show_contact'] ?? true) ? $organization->website : null,
        ]);
        foreach ($lines as $line) {
            $tcpdf->SetX($senderX);
            $tcpdf->Cell(85, 4, (string) $line, 0, 1, 'L', false, '', 1);
        }
        $this->renderRecipient($tcpdf, $invoice, $organization, InvoicePdfStyle::CUSTOMER_INFO_Y);

        $tcpdf->SetXY(15, 100);
        if ($this->template !== InvoicePdfTemplate::Airy) {
            $tcpdf->SetFillColor(...($this->template === InvoicePdfTemplate::Soft ? [235, 244, 239] : [234, 241, 245]));
            $tcpdf->Rect(15, 99, 180, 14, 'F');
        }
        $tcpdf->SetTextColor(...$accent);
        $tcpdf->SetFont('Helvetica', 'B', 8);
        $tcpdf->Cell(45, 5, $this->t('pdf_date'), 0, 0);
        $tcpdf->Cell(45, 5, $this->t('pdf_due_date'), 0, 0);
        $tcpdf->Cell(45, 5, $this->t('pdf_payment_terms'), 0, 0);
        $tcpdf->Cell(45, 5, $this->t('pdf_currency'), 0, 1);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
        $tcpdf->SetFont('Helvetica', '', 9);
        $tcpdf->Cell(45, 5, $invoice->issue_date->format('d.m.Y'), 0, 0);
        $tcpdf->Cell(45, 5, $invoice->due_date?->format('d.m.Y') ?? '', 0, 0);
        $tcpdf->Cell(45, 5, $invoice->payment_terms ? $this->paymentTermsLabel($invoice->payment_terms) : '', 0, 0);
        $tcpdf->Cell(45, 5, $invoice->currency ?? 'CHF', 0, 1);
        $tcpdf->Ln(5);

        if ($layout['show_references'] ?? true) {
            foreach (InvoicePayloadData::COMMERCIAL_REFERENCE_FIELDS as $field) {
                $reference = $invoice->getAttribute($field);
                if (is_string($reference) && $reference !== '') {
                    $tcpdf->MultiCell(0, 4, $this->t('pdf_'.$field).': '.$reference, 0, 'L');
                }
            }
        }
        if ($invoice->qr_reference) {
            $tcpdf->Cell(0, 4, $this->t('pdf_reference').': '.$invoice->qr_reference, 0, 1);
        }
        if (($invoice->tax_treatment ?? InvoiceTaxTreatment::Standard) === InvoiceTaxTreatment::ReverseCharge) {
            $tcpdf->Cell(0, 5, $this->t('pdf_reverse_charge'), 0, 1);
        }
        if (($layout['show_header'] ?? true) && $organization->invoice_header_text) {
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4, $organization->invoice_header_text, 0, 'L');
        }
        $tcpdf->Ln(4);
    }

    /** @return array{int, int, int} */
    private function modernAccent(): array
    {
        return match ($this->template) {
            InvoicePdfTemplate::Modern => [24, 46, 59],
            InvoicePdfTemplate::Airy => [44, 123, 179],
            InvoicePdfTemplate::Soft => [38, 105, 79],
            default => InvoicePdfStyle::COLOR_ACCENT,
        };
    }

    private function renderClassicHeader(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $layout = $organization->invoice_pdf_layout ?? [];
        $logoY = $layout['logo_y'] ?? InvoicePdfStyle::LOGO_Y;
        $logoHeight = $this->renderLogo($tcpdf, $organization, $layout['logo_x'] ?? InvoicePdfStyle::LOGO_X, $logoY, $layout['logo_width'] ?? InvoicePdfStyle::LOGO_WIDTH);

        // Organization info (top left, sender position on Swiss business letters)
        $tcpdf->SetFont('Helvetica', 'B', $layout['address_size'] ?? 10);
        $organizationY = $logoHeight > 0
            ? $logoY + $logoHeight + InvoicePdfStyle::LOGO_GAP
            : InvoicePdfStyle::MARGIN_TOP;
        $organizationX = $layout['sender_x'] ?? InvoicePdfStyle::ORGANIZATION_X;
        $tcpdf->SetXY($organizationX, $layout['sender_y'] ?? $organizationY);
        if ($layout['show_sender_name'] ?? true) {
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 5, $organization->legal_name ?? $organization->name, 0, 1, 'L');
        }

        $tcpdf->SetFont('Helvetica', '', $layout['address_size'] ?? 8);
        $orgAddress = array_filter([
            $organization->address,
            trim(($organization->postal_code ?? '').' '.($organization->city ?? '')),
            $this->countryName($organization->country ?? 'CH'),
        ]);
        foreach ($orgAddress as $line) {
            $tcpdf->SetX($organizationX);
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 4, $line, 0, 1, 'L');
        }
        if ($organization->vat_number) {
            $tcpdf->SetX($organizationX);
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
        $tcpdf->SetFont('Helvetica', 'B', $layout['title_size'] ?? InvoicePdfStyle::FONT_INVOICE_TITLE);
        $tcpdf->SetTextColor(...$this->modernAccent());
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
            if (($layout['show_references'] ?? true) && is_string($reference) && $reference !== '') {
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
        if (($layout['show_header'] ?? true) && $organization->invoice_header_text) {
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

        $layout = $organization->invoice_pdf_layout ?? [];
        $customerX = $layout['recipient_x'] ?? InvoicePdfStyle::CUSTOMER_X;
        $tcpdf->SetXY($customerX, $layout['recipient_y'] ?? $y);
        if (filled($customerDetails['salutation'] ?? null)) {
            $tcpdf->SetFont('Helvetica', '', 9);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, $customerDetails['salutation'], 0, 1, 'L');
            $tcpdf->SetX($customerX);
        }
        $tcpdf->SetFont('Helvetica', 'B', $layout['address_size'] ?? 10);
        $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 5, $customerDetails['name'], 0, 1, 'L');

        $tcpdf->SetFont('Helvetica', '', $layout['address_size'] ?? 9);
        $customerAddress = array_filter([
            $customerDetails['address'],
            trim(($customerDetails['postal_code'] ?? '').' '.($customerDetails['city'] ?? '')),
            $this->customerCountryLine($customerDetails, $organization),
        ]);
        foreach ($customerAddress as $line) {
            $tcpdf->SetX($customerX);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, $line, 0, 1, 'L');
        }
        if ($customerDetails['vat_number']) {
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->SetX($customerX);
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
        $layout = $organization->invoice_pdf_layout ?? [];
        $senderName = (string) ($organization->legal_name ?? $organization->name);
        $cityLine = trim(($organization->postal_code ?? '').' '.($organization->city ?? ''));

        // Sender (top left, below the logo)
        $logoY = $layout['logo_y'] ?? InvoicePdfStyle::LOGO_Y;
        $logoHeight = $this->renderLogo($tcpdf, $organization, $layout['logo_x'] ?? InvoicePdfStyle::LOGO_X, $logoY, $layout['logo_width'] ?? InvoicePdfStyle::LETTER_LOGO_WIDTH);
        $senderY = $logoHeight > 0
            ? $logoY + $logoHeight + InvoicePdfStyle::LOGO_GAP
            : InvoicePdfStyle::MARGIN_TOP;
        $senderX = $layout['sender_x'] ?? InvoicePdfStyle::ORGANIZATION_X;
        $tcpdf->SetXY($senderX, $layout['sender_y'] ?? $senderY);
        $tcpdf->SetFont('Helvetica', 'B', $layout['address_size'] ?? 10);
        if ($layout['show_sender_name'] ?? true) {
            $tcpdf->Cell(InvoicePdfStyle::ORGANIZATION_WIDTH, 5, $senderName, 0, 1, 'L');
        }
        $tcpdf->SetFont('Helvetica', '', $layout['address_size'] ?? 8);
        foreach (array_filter([$organization->address, $cityLine]) as $line) {
            $tcpdf->SetX($senderX);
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
        foreach (($layout['show_contact'] ?? true) ? $contactLines : [] as $line) {
            $tcpdf->SetX(InvoicePdfStyle::CUSTOMER_X);
            $tcpdf->Cell(InvoicePdfStyle::CUSTOMER_WIDTH, 4, (string) $line, 0, 1, 'L');
        }

        // Return-address line, visible in the envelope window
        $returnAddress = implode(' · ', array_filter([($layout['show_sender_name'] ?? true) ? $senderName : null, $organization->address, $cityLine]));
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
        $tcpdf->SetFont('Helvetica', 'B', $layout['title_size'] ?? InvoicePdfStyle::FONT_INVOICE_TITLE);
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
            if (($layout['show_references'] ?? true) && is_string($reference) && $reference !== '') {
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

        if (($layout['show_header'] ?? true) && $organization->invoice_header_text) {
            $tcpdf->Ln(3);
            $tcpdf->SetFont('Helvetica', '', 9);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4.5, $organization->invoice_header_text, 0, 'L');
        }

        $tcpdf->Ln(5);
    }

    private function renderLogo(TCPDF $tcpdf, Organization $organization, float $x, float $y, float $maxWidth = InvoicePdfStyle::LOGO_WIDTH): float
    {
        if (($organization->invoice_pdf_layout['show_logo'] ?? true) === false) {
            return 0.0;
        }
        $logoPath = $organization->logo_path;
        if (! $logoPath || dirname($logoPath) !== 'logos/'.$organization->id) {
            return 0.0;
        }

        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($logoPath));
        if ($root === false || $file !== $root.DIRECTORY_SEPARATOR.$logoPath || ! is_file($file)) {
            return 0.0;
        }

        // Read the tenant's uploaded raster logo here so TCPDF never needs access to private storage.
        $bytes = $disk->get($logoPath);
        $size = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if ($size === false || $size[0] <= 0 || $size[1] <= 0 || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return 0.0;
        }

        $ratio = $size[0] / $size[1];
        $maxHeight = isset($organization->invoice_pdf_layout['logo_width']) ? 45 : InvoicePdfStyle::LOGO_MAX_HEIGHT;
        $height = min($maxHeight, $maxWidth / $ratio);
        $tcpdf->Image('@'.$bytes, $x, $y, $height * $ratio, $height);

        return $height;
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

    private function renderLineItemHeadings(TCPDF $tcpdf, float $descriptionWidth, float $quantityWidth, bool $showDiscount): void
    {
        $tcpdf->SetFont('Helvetica', 'B', $this->textSize);
        $modern = in_array($this->template, [InvoicePdfTemplate::Modern, InvoicePdfTemplate::Airy, InvoicePdfTemplate::Soft], true);
        $fill = $this->template !== InvoicePdfTemplate::Airy;
        $tcpdf->SetFillColor(...($modern ? ($this->template === InvoicePdfTemplate::Soft ? [231, 242, 236] : $this->modernAccent()) : InvoicePdfStyle::COLOR_FILL));
        if ($modern) {
            $tcpdf->SetTextColor(...($this->template === InvoicePdfTemplate::Modern ? [255, 255, 255] : $this->modernAccent()));
        }
        $tcpdf->Cell($descriptionWidth, 6, $this->t('pdf_description'), 0, 0, 'L', $fill);
        $tcpdf->Cell($quantityWidth, 6, $this->t('pdf_quantity'), 0, 0, 'R', $fill);
        $tcpdf->Cell(InvoicePdfStyle::COL_UNIT_PRICE, 6, $this->t('pdf_unit_price'), 0, 0, 'R', $fill);
        if ($showDiscount) {
            $tcpdf->Cell(InvoicePdfStyle::COL_DISCOUNT, 6, $this->t('pdf_line_discount'), 0, 0, 'R', $fill);
        }
        $tcpdf->Cell(InvoicePdfStyle::COL_VAT, 6, $this->t('pdf_vat'), 0, 0, 'R', $fill);
        $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 6, $this->t('pdf_amount'), 0, 1, 'R', $fill);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
        $tcpdf->SetFont('Helvetica', '', $this->textSize);
    }

    public function renderLineItems(TCPDF $tcpdf, Invoice $invoice): void
    {
        $showDiscount = $invoice->lines->contains(fn (InvoiceLine $line) => $line->hasLineDiscount());
        $showUnits = $invoice->lines->contains(fn (InvoiceLine $line) => $line->type === InvoiceLineType::Item && $line->unit !== null);
        $quantityWidth = InvoicePdfStyle::COL_QUANTITY + ($showUnits ? InvoicePdfStyle::COL_UNIT_EXTRA : 0);
        $descriptionWidth = InvoicePdfStyle::COL_DESCRIPTION
            - ($showDiscount ? InvoicePdfStyle::COL_DISCOUNT : 0)
            - ($showUnits ? InvoicePdfStyle::COL_UNIT_EXTRA : 0);
        $this->renderLineItemHeadings($tcpdf, $descriptionWidth, $quantityWidth, $showDiscount);

        foreach ($invoice->lines as $line) {
            $discountLabel = '';
            if ($line->type === InvoiceLineType::Discount && $line->discount_type === 'percentage') {
                $lineTotal = Money::negate($line->amount);
                $qtyLabel = '—';
                $priceLabel = $line->unit_price.'%';
            } elseif ($line->type === InvoiceLineType::Discount) {
                $lineTotal = Money::negate($line->amount);
                $qtyLabel = number_format((float) $line->quantity, 2);
                $priceLabel = number_format((float) $line->unit_price, 2);
            } else {
                $lineTotal = $line->hasLineDiscount()
                    ? (string) $line->amount
                    : Money::multiply2((string) $line->quantity, (string) $line->unit_price);
                $qtyLabel = number_format((float) $line->quantity, 2);
                if ($line->unit !== null) {
                    $qtyLabel .= ' '.$line->unit->shortLabel($this->locale);
                }
                $priceLabel = number_format((float) $line->unit_price, 2);
                if ($line->hasLineDiscount()) {
                    $discountLabel = $this->formatPercent((string) $line->discount_percent);
                }
            }
            $vatLabel = $line->vatRate ? ($line->vatRate->rate.'%') : '-';

            $descText = str_replace(["\r\n", "\r"], "\n", (string) $line->description);
            $rowY = $tcpdf->GetY();
            $lineCount = max(1, $tcpdf->getNumLines($descText, $descriptionWidth));
            $rowHeight = max(5.0, $lineCount * 4.0);
            if ($rowY + $rowHeight > $tcpdf->getPageHeight() - $tcpdf->getBreakMargin()) {
                $tcpdf->AddPage();
                $this->renderLineItemHeadings($tcpdf, $descriptionWidth, $quantityWidth, $showDiscount);
                $rowY = $tcpdf->GetY();
            }

            $tcpdf->MultiCell($descriptionWidth, 4, $descText, 0, 'L', false, 0);
            $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT + $descriptionWidth, $rowY);
            $tcpdf->Cell($quantityWidth, $rowHeight, $qtyLabel, 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_UNIT_PRICE, $rowHeight, $priceLabel, 0, 0, 'R');
            if ($showDiscount) {
                $tcpdf->Cell(InvoicePdfStyle::COL_DISCOUNT, $rowHeight, $discountLabel, 0, 0, 'R');
            }
            $tcpdf->Cell(InvoicePdfStyle::COL_VAT, $rowHeight, $vatLabel, 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, $rowHeight, number_format((float) $lineTotal, 2), 0, 1, 'R');
            $tcpdf->SetY($rowY + $rowHeight);
        }

        // Bottom border
        $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH, 0, '', 'T', 1);
    }

    /** Format a percentage without superfluous trailing zeros ("10%", "12.5%"). */
    private function formatPercent(string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').'%';
    }

    public function renderTotals(TCPDF $tcpdf, Invoice $invoice, Organization $organization): void
    {
        $tcpdf->Ln(2);
        $tcpdf->SetFont('Helvetica', '', InvoicePdfStyle::FONT_TOTALS);

        // Subtotal
        $tcpdf->Cell(InvoicePdfStyle::TOTALS_LABEL_WIDTH, 5, $this->t('pdf_subtotal'), 0, 0, 'R');
        $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 5, number_format((float) $invoice->subtotal, 2), 0, 1, 'R');

        // VAT
        if ((float) $invoice->vat_amount !== 0.0) {
            $tcpdf->Cell(InvoicePdfStyle::TOTALS_LABEL_WIDTH, 5, $this->t('pdf_vat_total'), 0, 0, 'R');
            $tcpdf->Cell(InvoicePdfStyle::COL_AMOUNT, 5, number_format((float) $invoice->vat_amount, 2), 0, 1, 'R');
        }

        // Total
        $tcpdf->SetFont('Helvetica', 'B', InvoicePdfStyle::FONT_TOTALS_GRAND);
        $tcpdf->SetTextColor(...$this->modernAccent());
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
        if (($organization->invoice_pdf_layout['show_footer'] ?? true) && $organization->invoice_footer_text) {
            $tcpdf->Ln(4);
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->MultiCell(InvoicePdfStyle::COL_TOTAL_WIDTH, 3.5, $organization->invoice_footer_text, 0, 'L');
            $tcpdf->SetTextColor(0, 0, 0);
        }
    }

    /**
     * Print bank transfer details for accounts that cannot carry a Swiss
     * QR-bill (non-CH/LI IBAN or a currency other than CHF/EUR). EUR
     * transfers to a SEPA IBAN also get an EPC QR code ("GiroCode").
     */
    public function renderBankTransferDetails(TCPDF $tcpdf, Invoice $invoice, Organization $organization, string $iban, ?string $bic, ?string $bankName): void
    {
        $currency = strtoupper((string) ($invoice->currency ?: 'CHF'));
        $total = (string) $invoice->total;
        if (! is_numeric($total)) {
            return;
        }
        $amount = bcadd($total, '0', 2);
        if (bccomp($amount, '0', 2) <= 0) {
            return;
        }

        $beneficiary = (string) ($organization->legal_name ?? $organization->name);
        $reference = $this->bankTransferReference($invoice);
        $epcQrPayload = $this->epcQrPayload($invoice, $organization, $iban, $bic);
        $showEpcQr = $epcQrPayload !== null;

        $rows = array_filter([
            [$this->t('pdf_beneficiary'), $beneficiary],
            [$this->t('pdf_iban'), trim(chunk_split($iban, 4, ' '))],
            filled($bic) ? [$this->t('pdf_bic'), strtoupper((string) $bic)] : null,
            filled($bankName) ? [$this->t('pdf_bank'), $bankName] : null,
            [$this->t('pdf_amount'), $currency.' '.number_format((float) $amount, 2)],
            [$this->t('pdf_reference'), $reference],
        ]);

        $blockHeight = max(12 + count($rows) * 5, $showEpcQr ? InvoicePdfStyle::EPC_QR_SIZE + 10 : 0);
        $bottomGap = max($tcpdf->getBreakMargin(), InvoicePdfStyle::BANK_TRANSFER_BOTTOM_GAP);
        if ($tcpdf->GetY() + 8 + $blockHeight > $tcpdf->getPageHeight() - $bottomGap) {
            $tcpdf->AddPage();
            $tcpdf->SetFillColor(255, 255, 255);
            $tcpdf->Rect(0, 0, $tcpdf->getPageWidth(), $tcpdf->getPageHeight(), 'F');
            $tcpdf->SetY(InvoicePdfStyle::MARGIN_TOP);
        } else {
            $tcpdf->Ln(8);
        }

        $blockY = $tcpdf->GetY();
        $tcpdf->SetDrawColor(...InvoicePdfStyle::COLOR_RULE);
        $tcpdf->Line(InvoicePdfStyle::MARGIN_LEFT, $blockY, InvoicePdfStyle::MARGIN_LEFT + InvoicePdfStyle::COL_TOTAL_WIDTH, $blockY);
        $tcpdf->SetY($blockY + 3);

        $tcpdf->SetFont('Helvetica', 'B', 10);
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_ACCENT);
        $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH, 6, $this->t('pdf_bank_transfer_title'), 0, 1, 'L');
        $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);

        $textWidth = $showEpcQr
            ? InvoicePdfStyle::COL_TOTAL_WIDTH - InvoicePdfStyle::EPC_QR_SIZE - 10
            : InvoicePdfStyle::COL_TOTAL_WIDTH;
        foreach ($rows as [$label, $value]) {
            $tcpdf->SetFont('Helvetica', '', 9);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->Cell(InvoicePdfStyle::BANK_TRANSFER_LABEL_WIDTH, 5, $label, 0, 0, 'L');
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
            $tcpdf->SetFont('Helvetica', 'B', 9);
            $tcpdf->Cell($textWidth - InvoicePdfStyle::BANK_TRANSFER_LABEL_WIDTH, 5, $value, 0, 1, 'L');
        }

        if ($showEpcQr) {
            $tcpdf->write2DBarcode(
                $epcQrPayload,
                'QRCODE,M',
                InvoicePdfStyle::MARGIN_LEFT + InvoicePdfStyle::COL_TOTAL_WIDTH - InvoicePdfStyle::EPC_QR_SIZE,
                $blockY + 4,
                InvoicePdfStyle::EPC_QR_SIZE,
                InvoicePdfStyle::EPC_QR_SIZE,
            );
            $tcpdf->SetFont('Helvetica', '', 7);
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_GRAY);
            $tcpdf->SetXY(InvoicePdfStyle::MARGIN_LEFT, max($tcpdf->GetY(), $blockY + 4 + InvoicePdfStyle::EPC_QR_SIZE) + 1);
            $tcpdf->Cell(InvoicePdfStyle::COL_TOTAL_WIDTH, 4, $this->t('pdf_epc_qr_hint'), 0, 1, 'R');
            $tcpdf->SetTextColor(...InvoicePdfStyle::COLOR_BLACK);
        }
    }

    /**
     * EPC QR code ("GiroCode") payload for a SEPA EUR transfer to the given
     * IBAN, or null when the transfer cannot be expressed as an EPC QR code.
     */
    public function epcQrPayload(Invoice $invoice, Organization $organization, string $iban, ?string $bic): ?string
    {
        $total = (string) $invoice->total;
        if (! is_numeric($total)) {
            return null;
        }
        $amount = bcadd($total, '0', 2);
        if (! EpcQrPayload::supports($iban, (string) ($invoice->currency ?: 'CHF'), $amount)) {
            return null;
        }

        return EpcQrPayload::build(
            (string) ($organization->legal_name ?? $organization->name),
            $iban,
            $bic,
            $amount,
            $this->bankTransferReference($invoice),
        );
    }

    /**
     * Remittance information for a bank transfer: the ISO 11649 creditor
     * reference when one exists, otherwise the invoice number.
     */
    public function bankTransferReference(Invoice $invoice): string
    {
        if ($invoice->qr_type === 'SCOR' && filled($invoice->qr_reference)) {
            return (string) $invoice->qr_reference;
        }

        return (string) ($invoice->number ?? '');
    }

    /**
     * Draw the page footer. The page numbers are passed in rather than taken
     * from TCPDF's {pnb}/{nb} aliases, which TCPDF 7 only substitutes in its
     * own Footer() and would otherwise be printed literally.
     *
     * The letter template includes the same payment details as the payment part.
     *
     * @param  array{iban?: string, bic?: string|null, bank_name?: string|null}  $paymentDetails
     */
    public function renderFooter(TCPDF $tcpdf, Organization $organization, int $page, int $totalPages, array $paymentDetails = []): void
    {
        $template = $organization->invoice_pdf_template ?? InvoicePdfTemplate::Classic;
        switch ($template) {
            case InvoicePdfTemplate::Classic:
            case InvoicePdfTemplate::Modern:
            case InvoicePdfTemplate::Airy:
            case InvoicePdfTemplate::Soft:
                $this->renderClassicFooter($tcpdf, $organization, $page, $totalPages);
                break;
            case InvoicePdfTemplate::Letter:
                $this->renderLetterFooter($tcpdf, $organization, $page, $totalPages, $paymentDetails);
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

    /** @param array{iban?: string, bic?: string|null, bank_name?: string|null} $paymentDetails */
    private function renderLetterFooter(TCPDF $tcpdf, Organization $organization, int $page, int $totalPages, array $paymentDetails): void
    {
        $ruleY = $tcpdf->getPageHeight() - InvoicePdfStyle::LETTER_FOOTER_HEIGHT;
        $tcpdf->SetDrawColor(...InvoicePdfStyle::COLOR_RULE);
        $tcpdf->SetLineWidth(0.2);
        $tcpdf->Line(InvoicePdfStyle::MARGIN_LEFT, $ruleY, $tcpdf->getPageWidth() - InvoicePdfStyle::MARGIN_RIGHT, $ruleY);

        $iban = $paymentDetails['iban'] ?? '';
        $bic = $paymentDetails['bic'] ?? null;
        $columns = [
            array_filter([
                ($organization->invoice_pdf_layout['show_sender_name'] ?? true) ? (string) ($organization->legal_name ?? $organization->name) : null,
                $organization->address,
                trim(($organization->postal_code ?? '').' '.($organization->city ?? '')),
            ]),
            array_filter([
                filled($organization->phone) ? $this->t('pdf_phone').' '.$organization->phone : null,
                $organization->contact_email,
                $organization->website,
            ]),
            array_filter([
                $paymentDetails['bank_name'] ?? null,
                $iban !== '' ? 'IBAN '.trim(chunk_split(strtoupper($iban), 4, ' ')) : null,
                filled($bic) ? 'BIC '.strtoupper((string) $bic) : null,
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
