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
    /** @param array<string, mixed> $attributes */
    private function __construct(private array $attributes) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $attributes = array_intersect_key($data, array_flip([
            'invoice_header_text',
            'invoice_footer_text',
            'default_invoice_notes',
            'invoice_show_branding',
            'invoice_pdf_template',
            'invoice_pdf_layout',
            'phone',
            'website',
        ]));

        if (array_key_exists('invoice_show_branding', $attributes)) {
            $attributes['invoice_show_branding'] = (bool) $attributes['invoice_show_branding'];
        }

        if (isset($attributes['invoice_pdf_template'])) {
            $attributes['invoice_pdf_template'] = InvoicePdfTemplate::from((string) $attributes['invoice_pdf_template']);
        }

        if (is_array($attributes['invoice_pdf_layout'] ?? null)) {
            $attributes['invoice_pdf_layout'] = self::normalizePdfLayout($attributes['invoice_pdf_layout']);
        }

        return new self($attributes);
    }

    /**
     * Store the visibility flags as real booleans: the validator also accepts
     * "0" / "1" from form posts, which would otherwise end up in the JSON.
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    private static function normalizePdfLayout(array $layout): array
    {
        foreach ($layout as $key => $value) {
            if (str_starts_with($key, 'show_') && $value !== null) {
                $layout[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $layout;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
