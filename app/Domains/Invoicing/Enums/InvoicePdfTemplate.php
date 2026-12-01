<?php

namespace App\Domains\Invoicing\Enums;

/**
 * Layout of the invoice PDF, chosen per organization.
 *
 * - Classic: the original compact layout (sender top left, details in one line).
 * - Letter: a Swiss business letter with a return-address line above the
 *   recipient, place and date, a details table, and a footer with contact,
 *   bank and VAT details on every page.
 */
enum InvoicePdfTemplate: string
{
    case Classic = 'classic';
    case Letter = 'letter';
    case Modern = 'modern';
    case Airy = 'airy';
    case Soft = 'soft';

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
