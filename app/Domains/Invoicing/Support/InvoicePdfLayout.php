<?php

namespace App\Domains\Invoicing\Support;

use App\Domains\Organizations\Models\Organization;

/**
 * Per-organization overrides of the invoice PDF layout, read from the
 * `organizations.invoice_pdf_layout` JSON column.
 *
 * Every key is optional: a missing or null value means "use the template's
 * own default", so organizations without a custom layout keep the exact
 * output they had before. Positions are in millimetres from the top-left
 * corner of the A4 page, sizes are in points.
 *
 * Mandatory content (legal sender data on the payment part, the QR payment
 * slip, totals, VAT) is never affected by these settings.
 */
final readonly class InvoicePdfLayout
{
    public function __construct(
        public bool $showLogo = true,
        public bool $showSenderName = true,
        public bool $showContact = true,
        public bool $showReferences = true,
        public bool $showHeader = true,
        public bool $showFooter = true,
        public ?float $titleSize = null,
        public ?float $addressSize = null,
        public ?float $textSize = null,
        public ?float $logoX = null,
        public ?float $logoY = null,
        public ?float $logoWidth = null,
        public ?float $senderX = null,
        public ?float $senderY = null,
        public ?float $recipientX = null,
        public ?float $recipientY = null,
    ) {}

    public static function forOrganization(Organization $organization): self
    {
        return self::fromArray($organization->invoice_pdf_layout);
    }

    /**
     * Build the layout from the stored JSON. Booleans are normalized so that
     * values such as "0" or "false" hide the element, like a real `false`.
     *
     * @param  array<string, mixed>|null  $layout
     */
    public static function fromArray(?array $layout): self
    {
        $layout ??= [];

        return new self(
            showLogo: self::flag($layout, 'show_logo'),
            showSenderName: self::flag($layout, 'show_sender_name'),
            showContact: self::flag($layout, 'show_contact'),
            showReferences: self::flag($layout, 'show_references'),
            showHeader: self::flag($layout, 'show_header'),
            showFooter: self::flag($layout, 'show_footer'),
            titleSize: self::number($layout, 'title_size'),
            addressSize: self::number($layout, 'address_size'),
            textSize: self::number($layout, 'text_size'),
            logoX: self::number($layout, 'logo_x'),
            logoY: self::number($layout, 'logo_y'),
            logoWidth: self::number($layout, 'logo_width'),
            senderX: self::number($layout, 'sender_x'),
            senderY: self::number($layout, 'sender_y'),
            recipientX: self::number($layout, 'recipient_x'),
            recipientY: self::number($layout, 'recipient_y'),
        );
    }

    /**
     * Visibility flags default to `true` when absent or null.
     *
     * @param  array<string, mixed>  $layout
     */
    private static function flag(array $layout, string $key): bool
    {
        $value = $layout[$key] ?? null;
        if ($value === null) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * Numeric overrides are null (template default) when absent or not numeric.
     *
     * @param  array<string, mixed>  $layout
     */
    private static function number(array $layout, string $key): ?float
    {
        $value = $layout[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }
}
