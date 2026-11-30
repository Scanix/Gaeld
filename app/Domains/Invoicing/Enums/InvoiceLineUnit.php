<?php

namespace App\Domains\Invoicing\Enums;

/**
 * Unit of measure of an invoice item line.
 *
 * Values are UN/ECE Recommendation 20 codes (as used by EN 16931 / ZUGFeRD /
 * XRechnung), so the stored value stays language-neutral and can be mapped
 * 1:1 into structured e-invoices later. Labels are translated per locale.
 *
 * Keep in sync with resources/js/lib/invoiceUnits.js.
 */
enum InvoiceLineUnit: string
{
    case Piece = 'H87';
    case Hour = 'HUR';
    case Minute = 'MIN';
    case Day = 'DAY';
    case Week = 'WEE';
    case Month = 'MON';
    case Year = 'ANN';
    case LumpSum = 'LS';
    case Kilometre = 'KMT';
    case Metre = 'MTR';
    case SquareMetre = 'MTK';
    case Kilogram = 'KGM';
    case Litre = 'LTR';

    /** Full label, e.g. "Stunden" — used in forms. */
    public function label(?string $locale = null): string
    {
        return trans('app.unit_'.$this->value, [], $locale);
    }

    /** Compact label, e.g. "Std." — used next to the quantity on PDFs. */
    public function shortLabel(?string $locale = null): string
    {
        return trans('app.unit_short_'.$this->value, [], $locale);
    }
}
