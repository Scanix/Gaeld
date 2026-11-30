<?php

namespace App\Domains\Organizations\DTOs;

use App\Domains\Invoicing\Enums\InvoicePdfTemplate;

/**
 * Invoice settings from the "Invoice texts" form. Optional keys that are
 * missing from the request stay null and are not written, so older clients
 * that only send the texts do not reset the layout or contact fields.
 */
readonly class UpdateInvoiceSettingsData
{
    /**
     * @param  array<string, string|null>  $contactDetails  phone/website, only the keys that were sent
     */
    public function __construct(
        public ?string $invoiceHeaderText = null,
        public ?string $invoiceFooterText = null,
        public ?string $defaultInvoiceNotes = null,
        public ?bool $invoiceShowBranding = null,
        public ?InvoicePdfTemplate $invoicePdfTemplate = null,
        public array $contactDetails = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            invoiceHeaderText: $data['invoice_header_text'] ?? null,
            invoiceFooterText: $data['invoice_footer_text'] ?? null,
            defaultInvoiceNotes: $data['default_invoice_notes'] ?? null,
            invoiceShowBranding: array_key_exists('invoice_show_branding', $data) ? (bool) $data['invoice_show_branding'] : null,
            invoicePdfTemplate: isset($data['invoice_pdf_template']) ? InvoicePdfTemplate::from($data['invoice_pdf_template']) : null,
            contactDetails: array_intersect_key($data, array_flip(['phone', 'website'])),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'invoice_header_text' => $this->invoiceHeaderText,
            'invoice_footer_text' => $this->invoiceFooterText,
            'default_invoice_notes' => $this->defaultInvoiceNotes,
            ...($this->invoiceShowBranding !== null ? ['invoice_show_branding' => $this->invoiceShowBranding] : []),
            ...($this->invoicePdfTemplate !== null ? ['invoice_pdf_template' => $this->invoicePdfTemplate] : []),
            ...$this->contactDetails,
        ];
    }
}
