<?php

namespace App\Domains\Invoicing\Support;

use DOMDocument;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Sprain\SwissQrBill\PaymentPart\Output\DisplayOptions;
use Sprain\SwissQrBill\PaymentPart\Output\TcPdfOutput\TcPdfOutput;
use Sprain\SwissQrBill\QrBill;
use Sprain\SwissQrBill\QrCode\QrCode;
use TCPDF;

final class SwissQrInvoicePdf extends TCPDF
{
    private ?QrCode $paymentCode = null;

    public function drawPaymentPart(QrBill $bill, string $language): void
    {
        $output = new TcPdfOutput($bill, $language, $this);
        // Use the same Image() callback even when SwissQrBill defaults to ImageSVG().
        // The callback replaces the bitmap with the vector code and the fixed-size cross.
        $output->setQrCodeImageFormat(QrCode::FILE_FORMAT_PNG);
        $this->paymentCode = $bill->getQrCode(QrCode::FILE_FORMAT_SVG);

        try {
            $output->setDisplayOptions((new DisplayOptions)->setPrintable(false))->getPaymentPart();
            $this->assertPaymentCodeDrawn();
        } finally {
            $this->paymentCode = null;
        }
    }

    private function assertPaymentCodeDrawn(): void
    {
        if ($this->paymentCode !== null) {
            throw new RuntimeException('The payment part did not render the Swiss QR code.');
        }
    }

    // Draw the original 7 mm emblem separately (SIX §6.4).
    public function Image(mixed $_file, mixed $_x = null, mixed $_y = null, mixed $_w = 0, mixed $_h = 0, mixed ...$options): mixed
    {
        if ($this->paymentCode === null || (float) $_w !== 46.0 || (float) $_h !== 46.0 || ! is_string($_file) || ! str_starts_with($_file, "@\x89PNG\r\n\x1a\n")) {
            return parent::Image($_file, $_x, $_y, $_w, $_h, ...$options);
        }

        $code = $this->paymentCode;
        $this->paymentCode = null;
        $code->avoidCompactSvgs();
        $this->ImageSVG('@'.$this->withoutEmbeddedEmblem($code), $_x, $_y, 46, 46);

        $inset = (46 - 7) / 2;
        $cross = File::get(base_path('vendor/sprain/swiss-qr-bill/assets/swiss-cross.optimized.png'));

        return parent::Image('@'.$cross, $_x + $inset, $_y + $inset, 7, 7, 'PNG');
    }

    private function withoutEmbeddedEmblem(QrCode $code): string
    {
        // The library scales the emblem in pixels along with the QR modules.
        // Remove just that embedded bitmap before drawing it at a fixed print size.
        $svg = new DOMDocument;
        if (! $svg->loadXML($code->getAsString(QrCode::FILE_FORMAT_SVG), LIBXML_NONET) || $svg->doctype !== null) {
            throw new RuntimeException('Invalid Swiss QR vector image.');
        }

        $images = $svg->getElementsByTagNameNS('http://www.w3.org/2000/svg', 'image');
        $emblem = $images->item(0);
        if ($images->length !== 1 || $emblem === null) {
            throw new RuntimeException('Expected a single Swiss QR emblem.');
        }
        $emblem->remove();

        return $svg->saveXML() ?: throw new RuntimeException('Could not render the Swiss QR vector image.');
    }
}
