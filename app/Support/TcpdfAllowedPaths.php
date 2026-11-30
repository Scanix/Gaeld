<?php

namespace App\Support;

use Sprain\SwissQrBill\PaymentPart\Output\Element\Placeholder;

final class TcpdfAllowedPaths
{
    public static function define(): void
    {
        // The web front controller runs outside the installed QR-bill artwork.
        if (! defined('K_ALLOWED_PATHS')) {
            define('K_ALLOWED_PATHS', [
                Placeholder::PLACEHOLDER_TYPE_PAYABLE_BY['fileSvg'],
                Placeholder::PLACEHOLDER_TYPE_PAYABLE_BY_RECEIPT['fileSvg'],
                Placeholder::PLACEHOLDER_TYPE_AMOUNT['fileSvg'],
                Placeholder::PLACEHOLDER_TYPE_AMOUNT_RECEIPT['fileSvg'],
            ]);
        }
    }
}
