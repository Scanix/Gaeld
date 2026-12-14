<?php

namespace App\Domains\Invoicing\Support;

/**
 * Layout and style constants for the Swiss QR invoice PDF renderer.
 */
final class InvoicePdfStyle
{
    // Margins
    public const MARGIN_LEFT = 15;

    public const MARGIN_TOP = 15;

    public const MARGIN_RIGHT = 15;

    public const CONTENT_BOTTOM_MARGIN = 17;

    // Column widths (in mm)
    public const COL_DESCRIPTION = 80;

    public const COL_QUANTITY = 20;

    public const COL_UNIT_PRICE = 30;

    public const COL_VAT = 25;

    public const COL_AMOUNT = 25;

    // Optional per-line discount column; taken out of COL_DESCRIPTION when shown.
    public const COL_DISCOUNT = 16;

    // Extra quantity width when units are printed ("12.50 Std."); also taken out of COL_DESCRIPTION.
    public const COL_UNIT_EXTRA = 8;

    public const COL_TOTAL_WIDTH = self::COL_DESCRIPTION + self::COL_QUANTITY + self::COL_UNIT_PRICE + self::COL_VAT + self::COL_AMOUNT; // 180

    // X and Y positions
    public const ORGANIZATION_X = 15;

    public const ORGANIZATION_WIDTH = 85;

    public const CUSTOMER_X = 120;

    public const CUSTOMER_INFO_Y = 50;

    public const CUSTOMER_WIDTH = 75;

    public const INVOICE_TITLE_Y = 100;

    public const FOLD_MARK_X = 5;

    public const FOLD_MARK_LENGTH = 3;

    public const FOLD_MARK_TOP_Y = 105;

    public const PUNCH_MARK_Y = 148.5;

    public const FOLD_MARK_BOTTOM_Y = 210;

    public const TOTALS_LABEL_WIDTH = 155;

    // Legacy aliases kept for callers using the original style names.
    public const ORG_INFO_X = self::CUSTOMER_X;

    public const ORG_INFO_WIDTH = self::CUSTOMER_WIDTH;

    // Font sizes
    public const FONT_ORG_NAME = 10;

    public const FONT_ORG_DETAIL = 8;

    public const FONT_CUSTOMER_NAME = 10;

    public const FONT_CUSTOMER_DETAIL = 9;

    public const FONT_INVOICE_TITLE = 16;

    public const FONT_INVOICE_META = 9;

    public const FONT_TABLE_HEADER = 8;

    public const FONT_TABLE_ROW = 8;

    public const FONT_TOTALS = 9;

    public const FONT_TOTALS_GRAND = 11;

    public const FONT_NOTES = 8;

    public const FONT_HEADER_FOOTER_TEXT = 8;

    // Colors (RGB)
    public const COLOR_GRAY = [100, 100, 100];

    public const COLOR_DARK_GRAY = [80, 80, 80];

    public const COLOR_BLACK = [0, 0, 0];

    public const COLOR_FILL = [245, 245, 245];

    public const COLOR_RULE = [211, 220, 214];

    public const COLOR_ACCENT = [31, 76, 53];

    public const COLOR_LIGHT = [150, 160, 153];

    // Logo
    public const LOGO_X = 15;

    public const LOGO_Y = 15;

    public const LOGO_WIDTH = 28;

    public const LOGO_MAX_HEIGHT = 15;

    public const LOGO_GAP = 3;

    // Bank transfer details (non-Swiss accounts)
    public const BANK_TRANSFER_LABEL_WIDTH = 32;

    public const BANK_TRANSFER_BOTTOM_GAP = 18;

    public const EPC_QR_SIZE = 32;

    // Letter template
    public const LETTER_LOGO_WIDTH = 40;

    public const LETTER_RETURN_ADDRESS_Y = 45;

    public const LETTER_DATE_Y = 85;

    public const LETTER_DETAIL_LABEL_WIDTH = 32;

    public const LETTER_FOOTER_HEIGHT = 24;

    /** Distance between the return-address line and the top of the recipient address. */
    public const LETTER_RETURN_ADDRESS_GAP = self::CUSTOMER_INFO_Y - self::LETTER_RETURN_ADDRESS_Y;

    // Logo size limit once the organization sets its own logo width (InvoicePdfLayout::$logoWidth).
    public const CUSTOM_LOGO_MAX_HEIGHT = 45;

    // Modern templates (Modern, Airy, Soft): title top right, a rule under the
    // header, and a band with the invoice details above the line items.
    public const MODERN_TITLE_X = 105;

    public const MODERN_TITLE_Y = 17;

    public const MODERN_TITLE_WIDTH = 90;

    public const MODERN_RULE_Y = 39;

    public const MODERN_SENDER_Y = self::CUSTOMER_INFO_Y;

    public const MODERN_DETAILS_Y = self::INVOICE_TITLE_Y;

    public const MODERN_DETAILS_BAND_HEIGHT = 14;

    public const MODERN_DETAILS_COLUMN_WIDTH = 45;

    public const COLOR_WHITE = [255, 255, 255];

    public const COLOR_MODERN_ACCENT = [24, 46, 59];

    public const COLOR_MODERN_BAND = [234, 241, 245];

    public const COLOR_AIRY_ACCENT = [44, 123, 179];

    public const COLOR_SOFT_ACCENT = [38, 105, 79];

    public const COLOR_SOFT_BAND = [235, 244, 239];

    public const COLOR_SOFT_TABLE_HEADER = [231, 242, 236];

    // Language mapping for QR bill
    public const QR_LANGUAGE_MAP = ['en' => 'en', 'de' => 'de', 'fr' => 'fr', 'it' => 'it'];
}
