<?php

namespace App\Domains\Invoicing\DTOs;

/**
 * Result of rendering an invoice for the PDF settings preview.
 */
readonly class InvoicePdfPreview
{
    /**
     * @param  string  $pdf  Raw PDF bytes.
     * @param  list<array{0: string, 1: string}>  $overlaps  Pairs of header elements (e.g. ["logo", "title"]) whose drawn areas overlap.
     */
    public function __construct(
        public string $pdf,
        public array $overlaps = [],
    ) {}
}
