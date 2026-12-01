<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Models\VatRate;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Actions\RefreshInvoiceCustomerSnapshotAction;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use App\Domains\Invoicing\Services\SwissQrInvoiceService;
use App\Domains\Organizations\Models\Organization;
use Com\Tecnick\Pdf\Parser\Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * End-to-end coverage for the invoice PDF generation pipeline
 * (GenerateQrInvoicePdfAction -> InvoicePdfRenderer + SwissQrInvoiceService
 * + TCPDF). Previously this entire pipeline had zero real execution in the
 * test suite — GenerateQrInvoicePdfAction was only ever mocked, so a TCPDF
 * API break, a null-relation crash, or a malformed QR bill for edge-case
 * invoice data (credit notes, no VAT, long descriptions, non-Latin locale
 * text) would not be caught by CI.
 */
class GenerateQrInvoicePdfActionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Contact $customer;

    private VatRate $vatRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create([
            'name' => 'Test GmbH',
            'legal_name' => 'Test GmbH',
            'address' => 'Bahnhofstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
            'currency' => 'CHF',
        ]);

        BankAccount::create([
            'organization_id' => $this->org->id,
            'name' => 'QR-Bill account',
            'currency' => 'CHF',
            'qr_iban' => 'CH4431999123000889012',
            'is_default_for_invoicing' => true,
            'is_active' => true,
        ]);

        $this->customer = Contact::create([
            'organization_id' => $this->org->id,
            'name' => 'Client AG',
            'address' => 'Lagerstrasse 5',
            'postal_code' => '8004',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);

        $this->vatRate = VatRate::create([
            'organization_id' => $this->org->id,
            'name' => 'Standard',
            'rate' => 8.10,
            'code' => 'NORMAL',
            'is_default' => true,
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return [
            'english' => ['en'],
            'german' => ['de'],
            'french' => ['fr'],
            'italian' => ['it'],
        ];
    }

    #[DataProvider('locales')]
    public function test_renders_a_valid_pdf_for_a_standard_invoice_in_every_supported_locale(string $locale): void
    {
        $invoice = $this->makeInvoice('INV-PDF-'.$locale);

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, $locale);

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf), 'Rendered PDF should contain the invoice content + QR payment slip pages');
    }

    public function test_footer_gets_real_page_numbers_and_skips_the_qr_payment_page(): void
    {
        $invoice = $this->makeInvoice('INV-PDF-PAGES');
        $line = $invoice->lines->sole();
        for ($number = 1; $number <= 45; $number++) {
            $line->replicate()->fill(['description' => "Page test line {$number}"])->save();
        }
        $invoice->unsetRelation('lines');

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'en');
        $pageCount = preg_match_all('/\/Type\s*\/Page\b/', $pdf);
        $this->assertGreaterThan(2, $pageCount);

        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $numbers = [];
        foreach ($streams[1] as $stream) {
            $contents = @gzuncompress($stream);
            if ($contents !== false) {
                preg_match_all('/\((\d+\/\d+)\)\s*Tj/', $contents, $labels);
                array_push($numbers, ...$labels[1]);
            }
        }

        $this->assertSame(array_map(fn (int $page): string => "{$page}/{$pageCount}", range(1, $pageCount - 1)), $numbers);
    }

    public function test_renders_the_qr_payment_slip_from_the_public_directory(): void
    {
        // Without a debtor address the payment slip prints placeholder corner
        // marks, an SVG shipped with sprain/swiss-qr-bill. Web requests run
        // from public/, where TCPDF 7 may not read it unless it is allowed
        // explicitly ("Invalid SVG"). CLI runs start in the project root and
        // would hide the problem.
        $this->customer->update(['address' => null, 'postal_code' => null, 'city' => null]);
        $invoice = $this->makeInvoice('INV-PDF-PUBLIC-CWD');

        $pdf = $this->fromPublicDirectory(
            fn (): string => app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'de'),
        );

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_payment_page_draws_the_original_cross_at_seven_millimetres_in_the_qr_centre(): void
    {
        $pdf = $this->fromPublicDirectory(
            fn (): string => app(GenerateQrInvoicePdfAction::class)->execute($this->makeInvoice('INV-QR-CROSS'), $this->org, 'de'),
        );
        [, $objects] = (new Parser)->parse($pdf);
        $paymentPage = collect($objects)->collapse()->where(0, 'stream')->pluck('3.0')
            ->first(fn (string $stream): bool => str_contains($stream, '(Zahlteil) Tj'));
        $this->assertIsString($paymentPage);

        // With a complete debtor address, the emblem is the only raster on the payment page.
        $this->assertSame(1, preg_match('/q ([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm \/(\w+) Do Q/', $paymentPage, $draw));
        $mm = 25.4 / 72;
        $this->assertEqualsWithDelta(7, $draw[1] * $mm, 0.001);
        $this->assertEqualsWithDelta(7, $draw[2] * $mm, 0.001);
        $this->assertEqualsWithDelta(90, ($draw[3] + $draw[1] / 2) * $mm, 0.001);
        $this->assertEqualsWithDelta(232.5, 297 - ($draw[4] + $draw[2] / 2) * $mm, 0.001);

        $this->assertSame(1, preg_match('~/'.preg_quote($draw[5], '~').' (\d+) (\d+) R~', $pdf, $ref));
        $pixels = $objects[$ref[1].'_'.$ref[2]][1][3][0];
        $logo = imagecreatefrompng(base_path('vendor/sprain/swiss-qr-bill/assets/swiss-cross.optimized.png'));
        imagepalettetotruecolor($logo);
        $rowBytes = intdiv(imagesx($logo) + 7, 8);
        $this->assertSame($rowBytes * imagesy($logo), strlen($pixels));
        for ($y = 0; $y < imagesy($logo); $y++) {
            for ($x = 0; $x < imagesx($logo); $x++) {
                $white = (ord($pixels[$y * $rowBytes + intdiv($x, 8)]) & (128 >> ($x % 8))) !== 0;
                if ($white !== ((imagecolorat($logo, $x, $y) & 255) === 255)) {
                    $this->fail("The printed cross differs from the Swiss QR emblem at ({$x}, {$y}).");
                }
            }
        }
    }

    public function test_only_vendor_qr_marks_are_added_to_tcpdf_allowed_paths(): void
    {
        $assetDirectory = realpath(base_path('vendor/sprain/swiss-qr-bill/assets'));
        $this->assertNotFalse($assetDirectory);
        $this->assertEqualsCanonicalizing([
            $assetDirectory.'/marks_65x25mm.svg',
            $assetDirectory.'/marks_52x20mm.svg',
            $assetDirectory.'/marks_40x15mm.svg',
            $assetDirectory.'/marks_30x10mm.svg',
        ], array_map('realpath', K_ALLOWED_PATHS));
    }

    public function test_embeds_the_organization_logo_from_the_public_directory(): void
    {
        Storage::fake('local');
        $logoPath = 'logos/'.$this->org->id.'/logo.png';
        $logo = UploadedFile::fake()->image('logo.png', 400, 100);
        Storage::disk('local')->put($logoPath, (string) file_get_contents($logo->getPathname()));

        $otherLogoPath = 'logos/'.Str::uuid().'/logo.png';
        Storage::disk('local')->copy($logoPath, $otherLogoPath);

        $withoutLogo = $this->fromPublicDirectory(
            fn (): string => app(GenerateQrInvoicePdfAction::class)->execute($this->makeInvoice('INV-PDF-NO-LOGO'), $this->org, 'de'),
        );
        $this->org->update(['logo_path' => $logoPath]);
        $withLogo = $this->fromPublicDirectory(
            fn (): string => app(GenerateQrInvoicePdfAction::class)->execute($this->makeInvoice('INV-PDF-LOGO'), $this->org->fresh(), 'de'),
        );
        $this->org->update(['logo_path' => $otherLogoPath]);
        $foreignLogo = $this->fromPublicDirectory(
            fn (): string => app(GenerateQrInvoicePdfAction::class)->execute($this->makeInvoice('INV-PDF-OTHER-LOGO'), $this->org->fresh(), 'de'),
        );

        $this->assertSame(substr_count($withoutLogo, '/Subtype /Image'), substr_count($foreignLogo, '/Subtype /Image'));

        $this->assertSame(
            substr_count($withoutLogo, '/Subtype /Image') + 1,
            substr_count($withLogo, '/Subtype /Image'),
            'The organization logo should be embedded as an additional image',
        );
    }

    public function test_missing_due_date_does_not_cause_a_renderer_error(): void
    {
        $invoice = $this->makeInvoice('INV-PDF-NO-DUE-DATE');
        $invoice->update(['due_date' => null]);

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'en');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_regenerating_the_pdf_keeps_the_snapshot_until_it_is_explicitly_refreshed(): void
    {
        $invoice = $this->makeInvoice('INV-PDF-CONTACT-UPDATE');
        $snapshot = $this->customer->toInvoiceSnapshot();
        $invoice->update(['customer_snapshot' => $snapshot]);
        $renderedAddresses = [];

        $this->partialMock(InvoicePdfRenderer::class, function (MockInterface $mock) use (&$renderedAddresses): void {
            $mock->shouldReceive('renderInvoiceHeader')
                ->times(3)
                ->withArgs(function (\TCPDF $tcpdf, Invoice $candidate, Organization $organization) use (&$renderedAddresses): bool {
                    $renderedAddresses[] = $candidate->customerDetailsForDocument();

                    return true;
                })
                ->passthru();
        });
        $action = app(GenerateQrInvoicePdfAction::class);

        $firstPdf = $action->execute($invoice, $this->org, 'fr');
        $this->customer->update([
            'salutation' => 'Monsieur',
            'name' => 'Maël Exemple',
            'address' => "Rue de l'Exemple 10",
            'postal_code' => '2000',
            'city' => 'Neuchâtel',
            'country_name' => 'Suisse',
        ]);
        $secondPdf = $action->execute($invoice, $this->org, 'fr');

        $this->assertSame($snapshot, $renderedAddresses[1]);
        $this->assertSame($snapshot, $invoice->fresh()->customer_snapshot);

        $invoice = app(RefreshInvoiceCustomerSnapshotAction::class)->execute($invoice);
        $thirdPdf = $action->execute($invoice, $this->org, 'fr');

        $this->assertStringStartsWith('%PDF-', $firstPdf);
        $this->assertStringStartsWith('%PDF-', $secondPdf);
        $this->assertStringStartsWith('%PDF-', $thirdPdf);
        $this->assertSame('Lagerstrasse 5', $renderedAddresses[0]['address']);
        $this->assertSame('Monsieur', $renderedAddresses[2]['salutation']);
        $this->assertSame('Maël Exemple', $renderedAddresses[2]['name']);
        $this->assertSame("Rue de l'Exemple 10", $renderedAddresses[2]['address']);
        $this->assertSame('2000', $renderedAddresses[2]['postal_code']);
        $this->assertSame('Neuchâtel', $renderedAddresses[2]['city']);
        $this->assertSame('Suisse', $renderedAddresses[2]['country_name']);
        $this->assertSame($this->customer->toInvoiceSnapshot(), $invoice->fresh()->customer_snapshot);
    }

    public function test_credit_notes_cannot_generate_a_qr_payment_slip(): void
    {
        // Documents existing, intentional behavior: a QR-bill is a payment
        // request and cannot carry a negative amount, so credit notes
        // (negative totals) fail QR-bill validation. The controller
        // (InvoiceDocumentController::downloadQrPdf) catches this and shows
        // a friendly flash message via QrBillValidationMessageFormatter — it
        // is not a crash. This test locks in that the failure mode is a
        // handled QrBillValidationException, not an uncaught TCPDF/library error.
        $invoice = $this->makeInvoice('CN-PDF-001', InvoiceType::CreditNote, unitPrice: '-150.00');

        $this->expectException(QrBillValidationException::class);

        app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'en');
    }

    public function test_renders_without_a_vat_rate_on_the_line(): void
    {
        $invoice = $this->makeInvoice('INV-PDF-NOVAT', withVat: false);

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'en');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_renders_a_qr_invoice_without_a_customer_postal_code_or_city(): void
    {
        $this->customer->update([
            'address' => null,
            'postal_code' => null,
            'city' => null,
        ]);
        $invoice = $this->makeInvoice('INV-PDF-NO-DEBTOR-ADDRESS');

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'fr');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_renders_with_a_long_line_description_without_throwing(): void
    {
        $invoice = $this->makeInvoice('INV-PDF-LONGDESC', description: str_repeat('Consulting services rendered over multiple engagements. ', 5));

        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, 'en');

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    private static int $referenceSequence = 1;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function fromPublicDirectory(callable $callback): mixed
    {
        // Mirror a web request: working directory and front controller in public/.
        $previousDirectory = getcwd();
        $previousScript = $_SERVER['SCRIPT_FILENAME'] ?? null;
        chdir(public_path());
        $_SERVER['SCRIPT_FILENAME'] = public_path('index.php');

        try {
            return $callback();
        } finally {
            $_SERVER['SCRIPT_FILENAME'] = $previousScript;
            if ($previousDirectory !== false) {
                chdir($previousDirectory);
            }
        }
    }

    private function makeInvoice(
        string $number,
        InvoiceType $type = InvoiceType::Invoice,
        string $unitPrice = '150.00',
        bool $withVat = true,
        string $description = 'Consulting services',
    ): Invoice {
        $qrService = app(SwissQrInvoiceService::class);

        $subtotal = ltrim($unitPrice, '-');
        $vatAmount = $withVat ? bcmul($subtotal, '0.081', 2) : '0.00';
        $total = bcadd($subtotal, $vatAmount, 2);
        if (str_starts_with($unitPrice, '-')) {
            $subtotal = "-{$subtotal}";
            $vatAmount = "-{$vatAmount}";
            $total = "-{$total}";
        }

        $invoice = Invoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'type' => $type,
            'number' => $number,
            'status' => 'sent',
            'issue_date' => '2026-01-15',
            'due_date' => '2026-02-15',
            'currency' => 'CHF',
            'subtotal' => $subtotal,
            'vat_amount' => $vatAmount,
            'total' => $total,
            'qr_reference' => $qrService->generateQrReference('00000', (string) self::$referenceSequence++),
            'qr_type' => 'QRR',
            'qr_iban' => 'CH4431999123000889012',
        ]);

        InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => $description,
            'quantity' => '1.00',
            'unit_price' => $unitPrice,
            'amount' => $subtotal,
            'vat_rate_id' => $withVat ? $this->vatRate->id : null,
            'vat_amount' => $vatAmount,
        ]);

        return $invoice->fresh(['customer', 'lines.vatRate']);
    }
}
