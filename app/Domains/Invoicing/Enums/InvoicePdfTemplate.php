<?php

namespace App\Domains\Invoicing\Enums;

use App\Domains\Invoicing\Support\InvoicePdfStyle;

/**
 * Layout of the invoice PDF, chosen per organization.
 *
 * - Classic: the original compact layout (sender top left, details in one line).
 * - Letter: a Swiss business letter with a return-address line above the
 *   recipient, place and date, a details table, and a footer with contact,
 *   bank and VAT details on every page.
 * - Modern, Airy, Soft: three colour variants of one modern layout (title top
 *   right, details band above the line items). Modern uses a dark contrasting
 *   table header, Airy has no filled areas, Soft uses pale green fills. They
 *   share the classic footer.
 */
enum InvoicePdfTemplate: string
{
    case Classic = 'classic';
    case Letter = 'letter';
    case Modern = 'modern';
    case Airy = 'airy';
    case Soft = 'soft';

    /** Whether the template uses the shared modern header and table styling. */
    public function isModern(): bool
    {
        return in_array($this, [self::Modern, self::Airy, self::Soft], true);
    }

    /**
     * Accent colour of titles, labels and the grand total.
     *
     * @return array{int, int, int}
     */
    public function accentColor(): array
    {
        return match ($this) {
            self::Modern => InvoicePdfStyle::COLOR_MODERN_ACCENT,
            self::Airy => InvoicePdfStyle::COLOR_AIRY_ACCENT,
            self::Soft => InvoicePdfStyle::COLOR_SOFT_ACCENT,
            self::Classic, self::Letter => InvoicePdfStyle::COLOR_ACCENT,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $template) => $template->value, self::cases());
    }

    /** @return array<int, array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $template) => [
            'value' => $template->value,
            'label' => __('app.invoice_pdf_template_'.$template->value),
        ], self::cases());
    }
}
