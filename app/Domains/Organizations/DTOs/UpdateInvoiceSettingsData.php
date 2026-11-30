<?php

namespace App\Domains\Organizations\DTOs;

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
        ]));

        if (array_key_exists('invoice_show_branding', $attributes)) {
            $attributes['invoice_show_branding'] = (bool) $attributes['invoice_show_branding'];
        }

        return new self($attributes);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
