<?php

namespace Tests\Unit\Invoicing;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use App\Domains\Invoicing\Support\InvoicePdfStyle;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TCPDF;
use Tests\TestCase;

class InvoicePdfRendererTest extends TestCase
{
    public function test_sender_name_visibility_applies_to_each_template_and_sender_address(): void
    {
        $invoice = new Invoice(['issue_date' => '2026-01-15']);
        $invoice->setRelation('customer', new Contact(['name' => 'Recipient', 'address' => 'Customer Street']));

        foreach (InvoicePdfTemplate::cases() as $template) {
            foreach ([null, true, false, '0'] as $showName) {
                $layout = $showName === null ? [] : ['show_sender_name' => $showName];
                $organization = new Organization([
                    'name' => 'Distinctive Sender Company', 'address' => 'Sender Street',
                    'postal_code' => '8000', 'city' => 'Zurich', 'country' => 'CH',
                    'invoice_pdf_template' => $template, 'invoice_pdf_layout' => $layout,
                ]);
                $pdf = new class extends TCPDF
                {
                    public array $printed = [];

                    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M'): void
                    {
                        $this->printed[] = (string) $txt;
                        parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
                    }
                };
                $pdf->setPrintHeader(false);
                $pdf->setPrintFooter(false);
                $pdf->AddPage();
                $renderer = app(InvoicePdfRenderer::class);
                $renderer->renderInvoiceHeader($pdf, $invoice, $organization);
                $renderer->renderFooter($pdf, $organization, 1, 1);
                $content = implode(' ', $pdf->printed);

                if ($showName === false || $showName === '0') {
                    $this->assertStringNotContainsString('Distinctive Sender Company', $content, $template->value);
                } else {
                    $this->assertStringContainsString('Distinctive Sender Company', $content, $template->value);
                }
                $this->assertStringContainsString('Sender Street', $content, $template->value);
            }
        }
    }

    public function test_custom_layout_moves_addresses_and_hides_optional_references(): void
    {
        $organization = new Organization(['name' => 'Sender', 'invoice_pdf_layout' => [
            'sender_x' => 20, 'sender_y' => 30, 'recipient_x' => 125, 'recipient_y' => 55,
            'show_references' => false,
        ]]);
        $invoice = new Invoice(['issue_date' => '2026-01-15', 'customer_reference' => 'SECRET-REF']);
        $invoice->setRelation('customer', new Contact(['name' => 'Customer']));
        $pdf = new class extends TCPDF
        {
            public array $positions = [];

            public array $printed = [];

            public function setXY($x, $y, $rtloff = false): void
            {
                $this->positions[] = [(float) $x, (float) $y];
                parent::setXY($x, $y, $rtloff);
            }

            public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false, $ln = 1, $x = null, $y = null, $reseth = true, $stretch = 0, $ishtml = false, $autopadding = true, $maxh = 0, $valign = 'T', $fitcell = false)
            {
                $this->printed[] = (string) $txt;

                return parent::MultiCell($w, $h, $txt, $border, $align, $fill, $ln, $x, $y, $reseth, $stretch, $ishtml, $autopadding, $maxh, $valign, $fitcell);
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        app(InvoicePdfRenderer::class)->renderInvoiceHeader($pdf, $invoice, $organization);

        $this->assertContains([20.0, 30.0], $pdf->positions);
        $this->assertContains([125.0, 55.0], $pdf->positions);
        $this->assertStringNotContainsString('SECRET-REF', implode(' ', $pdf->printed));
    }

    public function test_renders_sender_left_and_recipient_in_the_right_address_window(): void
    {
        $organization = new Organization([
            'name' => 'Sender GmbH',
            'legal_name' => 'Sender GmbH',
            'address' => 'Senderstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);
        $customer = new Contact([
            'name' => 'Recipient AG',
            'address' => 'Recipientstrasse 2',
            'postal_code' => '3000',
            'city' => 'Bern',
            'country' => 'CH',
        ]);
        $invoice = new Invoice([
            'type' => InvoiceType::Invoice,
            'issue_date' => Carbon::parse('2026-01-15'),
            'due_date' => Carbon::parse('2026-02-15'),
            'currency' => 'CHF',
        ]);
        $invoice->setRelation('customer', $customer);

        $tcpdf = new class extends TCPDF
        {
            /** @var array<int, array{x: float, y: float}> */
            public array $positions = [];

            public function setXY($x, $y, $rtloff = false): void
            {
                $this->positions[] = ['x' => (float) $x, 'y' => (float) $y];

                parent::setXY($x, $y, $rtloff);
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();

        app(InvoicePdfRenderer::class)->renderInvoiceHeader($tcpdf, $invoice, $organization);

        $this->assertEquals(['x' => 15.0, 'y' => 15.0], $tcpdf->positions[0]);
        $this->assertEquals(['x' => 120.0, 'y' => 50.0], $tcpdf->positions[1]);
    }

    public function test_prints_supplied_commercial_references_with_the_invoice_locale(): void
    {
        $invoice = new Invoice([
            'issue_date' => '2026-11-23',
            'customer_reference' => 'DEPT-17',
            'purchase_order_reference' => 'PO-23',
            'delivery_reference' => 'SHIP-12',
        ]);
        $invoice->setRelation('customer', null);
        $invoice->setAttribute('external_id', 'SYNC-ONLY-123');
        $organization = new Organization(['name' => 'Sender GmbH']);
        $pdf = new class extends TCPDF
        {
            /** @var list<string> */
            public array $printed = [];

            public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false, $ln = 1, $x = null, $y = null, $reseth = true, $stretch = 0, $ishtml = false, $autopadding = true, $maxh = 0, $valign = 'T', $fitcell = false)
            {
                $this->printed[] = (string) $txt;

                return parent::MultiCell($w, $h, $txt, $border, $align, $fill, $ln, $x, $y, $reseth, $stretch, $ishtml, $autopadding, $maxh, $valign, $fitcell);
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $renderer = app(InvoicePdfRenderer::class);
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            $pdf->AddPage();
            $pdf->printed = [];
            $renderer->setLocale($locale)->renderInvoiceHeader($pdf, $invoice, $organization);
            foreach (['customer_reference', 'purchase_order_reference', 'delivery_reference'] as $field) {
                $this->assertContains(__('app.pdf_'.$field, [], $locale).': '.$invoice->getAttribute($field), $pdf->printed);
            }
            $this->assertStringNotContainsString('SYNC-ONLY-123', implode(' ', $pdf->printed));
        }
        $invoice->delivery_reference = null;
        $pdf->AddPage();
        $pdf->printed = [];
        $renderer->setLocale('en')->renderInvoiceHeader($pdf, $invoice, $organization);
        $this->assertStringNotContainsString('Delivery reference', implode(' ', $pdf->printed));
    }

    public function test_prints_the_customer_number_saved_on_the_invoice_in_its_locale(): void
    {
        $customer = ['name' => 'Client SA', 'address' => null, 'postal_code' => null, 'city' => null, 'country' => 'CH', 'vat_number' => null];
        $invoice = new Invoice(['issue_date' => '2027-01-02', 'customer_snapshot' => [...$customer, 'customer_number' => '0042']]);
        // A later change on the contact must not reach the invoice.
        $invoice->setRelation('customer', new Contact(['name' => 'Client SA', 'customer_number' => '9999']));
        $organization = new Organization(['name' => 'Sender GmbH']);
        $pdf = new class extends TCPDF
        {
            /** @var list<string> */
            public array $printed = [];

            public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false, $ln = 1, $x = null, $y = null, $reseth = true, $stretch = 0, $ishtml = false, $autopadding = true, $maxh = 0, $valign = 'T', $fitcell = false)
            {
                $this->printed[] = (string) $txt;

                return parent::MultiCell($w, $h, $txt, $border, $align, $fill, $ln, $x, $y, $reseth, $stretch, $ishtml, $autopadding, $maxh, $valign, $fitcell);
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $renderer = app(InvoicePdfRenderer::class);
        foreach (['de' => 'Kunden-Nr.', 'en' => 'Customer no.', 'fr' => 'N° client', 'it' => 'N. cliente'] as $locale => $label) {
            $pdf->AddPage();
            $pdf->printed = [];
            $renderer->setLocale($locale)->renderInvoiceHeader($pdf, $invoice, $organization);
            $this->assertContains($label.': 0042', $pdf->printed);
        }

        $invoice->customer_snapshot = $customer;
        $pdf->AddPage();
        $pdf->printed = [];
        $renderer->setLocale('en')->renderInvoiceHeader($pdf, $invoice, $organization);
        $this->assertStringNotContainsString('Customer no.', implode(' ', $pdf->printed));
    }

    public function test_constrains_a_portrait_logo_before_rendering_the_sender_address(): void
    {
        Storage::fake('local');
        $logo = UploadedFile::fake()->image('portrait-logo.jpg', 100, 400);
        $organizationId = (string) Str::uuid();
        $logoPath = 'logos/'.$organizationId.'/portrait-logo.jpg';
        Storage::disk('local')->put($logoPath, file_get_contents($logo->getPathname()));

        $organization = new Organization([
            'name' => 'Sender GmbH',
            'legal_name' => 'Sender GmbH',
            'address' => 'Senderstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
            'logo_path' => $logoPath,
        ]);
        $organization->id = $organizationId;
        $customer = new Contact([
            'name' => 'Recipient AG',
            'address' => 'Recipientstrasse 2',
            'postal_code' => '3000',
            'city' => 'Bern',
            'country' => 'CH',
        ]);
        $invoice = new Invoice([
            'type' => InvoiceType::Invoice,
            'issue_date' => Carbon::parse('2026-01-15'),
            'due_date' => Carbon::parse('2026-02-15'),
            'currency' => 'CHF',
        ]);
        $invoice->setRelation('customer', $customer);

        $tcpdf = new class extends TCPDF
        {
            /** @var array<int, array{w: float, h: float}> */
            public array $capturedImages = [];

            public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = []): void
            {
                $this->capturedImages[] = ['w' => (float) $w, 'h' => (float) $h];
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();

        app(InvoicePdfRenderer::class)->renderInvoiceHeader($tcpdf, $invoice, $organization);

        $this->assertCount(1, $tcpdf->capturedImages);
        $this->assertLessThanOrEqual(InvoicePdfStyle::LOGO_MAX_HEIGHT, $tcpdf->capturedImages[0]['h']);
        $this->assertGreaterThan(InvoicePdfStyle::MARGIN_TOP, $tcpdf->GetY());
    }

    public function test_custom_logo_can_be_wider_than_the_default_limit(): void
    {
        Storage::fake('local');
        $logo = UploadedFile::fake()->image('wide.png', 400, 100);
        $organization = new Organization(['name' => 'Sender', 'invoice_pdf_layout' => ['logo_width' => 90]]);
        $organization->id = (string) Str::uuid();
        $organization->logo_path = 'logos/'.$organization->id.'/logo.png';
        Storage::disk('local')->put($organization->logo_path, file_get_contents($logo->getPathname()));
        $invoice = new Invoice(['issue_date' => '2026-01-15']);
        $invoice->setRelation('customer', null);

        $pdf = new class extends TCPDF
        {
            public array $images = [];

            public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = []): void
            {
                $this->images[] = ['width' => (float) $w, 'height' => (float) $h];
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        app(InvoicePdfRenderer::class)->renderInvoiceHeader($pdf, $invoice, $organization);

        $this->assertCount(1, $pdf->images);
        $this->assertEquals(90.0, $pdf->images[0]['width']);
        $this->assertEquals(22.5, $pdf->images[0]['height']);
    }

    public function test_default_layouts_report_no_overlapping_header_elements(): void
    {
        foreach (InvoicePdfTemplate::cases() as $template) {
            $renderer = $this->renderHeaderWithLogo($template, []);

            $this->assertSame([], $renderer->headerOverlaps(), $template->value);
        }
    }

    public function test_wide_logo_overlapping_the_modern_title_is_reported(): void
    {
        $renderer = $this->renderHeaderWithLogo(InvoicePdfTemplate::Modern, ['logo_x' => 65, 'logo_y' => 10, 'logo_width' => 90]);

        $this->assertContains(['logo', 'title'], $renderer->headerOverlaps());
    }

    public function test_sender_moved_onto_the_recipient_is_reported(): void
    {
        $renderer = $this->renderHeaderWithLogo(InvoicePdfTemplate::Classic, ['sender_x' => 100, 'sender_y' => 50, 'recipient_x' => 105, 'recipient_y' => 50]);

        $this->assertContains(['sender', 'recipient'], $renderer->headerOverlaps());
    }

    /**
     * Render only the header with a 4:1 logo, a full sender and a recipient.
     *
     * @param  array<string, mixed>  $layout
     */
    private function renderHeaderWithLogo(InvoicePdfTemplate $template, array $layout): InvoicePdfRenderer
    {
        Storage::fake('local');
        $logo = UploadedFile::fake()->image('wide.png', 400, 100);
        $organization = new Organization([
            'name' => 'Distinctive Sender Company', 'address' => 'Sender Street 12',
            'postal_code' => '8000', 'city' => 'Zurich', 'country' => 'CH', 'vat_number' => 'CHE-123.456.789 MWST',
            'phone' => '044 000 00 00', 'contact_email' => 'billing@example.ch', 'website' => 'www.example.ch',
            'invoice_pdf_template' => $template, 'invoice_pdf_layout' => $layout,
        ]);
        $organization->id = (string) Str::uuid();
        $organization->logo_path = 'logos/'.$organization->id.'/logo.png';
        Storage::disk('local')->put($organization->logo_path, file_get_contents($logo->getPathname()));
        $invoice = new Invoice(['issue_date' => '2026-01-15', 'number' => 'INV-2026-001']);
        $invoice->setRelation('customer', new Contact([
            'name' => 'Recipient AG', 'address' => 'Customer Street 5', 'postal_code' => '3000', 'city' => 'Bern', 'country' => 'CH',
        ]));

        $pdf = new TCPDF;
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $renderer = app(InvoicePdfRenderer::class);
        $renderer->renderInvoiceHeader($pdf, $invoice, $organization);

        return $renderer;
    }

    public function test_logo_hidden_by_a_string_flag_is_not_drawn(): void
    {
        Storage::fake('local');
        $logo = UploadedFile::fake()->image('logo.png', 200, 100);
        $organization = new Organization(['name' => 'Sender', 'invoice_pdf_layout' => ['show_logo' => '0']]);
        $organization->id = (string) Str::uuid();
        $organization->logo_path = 'logos/'.$organization->id.'/logo.png';
        Storage::disk('local')->put($organization->logo_path, file_get_contents($logo->getPathname()));
        $invoice = new Invoice(['issue_date' => '2026-01-15']);
        $invoice->setRelation('customer', null);

        $pdf = new class extends TCPDF
        {
            public int $images = 0;

            public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = []): void
            {
                $this->images++;
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        app(InvoicePdfRenderer::class)->renderInvoiceHeader($pdf, $invoice, $organization);

        $this->assertSame(0, $pdf->images);
    }

    public function test_letter_return_address_follows_a_moved_recipient(): void
    {
        $organization = new Organization([
            'name' => 'Sender', 'address' => 'Sender Street', 'postal_code' => '8000', 'city' => 'Zurich',
            'invoice_pdf_template' => InvoicePdfTemplate::Letter,
            'invoice_pdf_layout' => ['recipient_x' => 125, 'recipient_y' => 60],
        ]);
        $invoice = new Invoice(['issue_date' => '2026-01-15']);
        $invoice->setRelation('customer', new Contact(['name' => 'Customer']));
        $pdf = new class extends TCPDF
        {
            public array $positions = [];

            public function setXY($x, $y, $rtloff = false): void
            {
                $this->positions[] = [(float) $x, (float) $y];
                parent::setXY($x, $y, $rtloff);
            }
        };
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        app(InvoicePdfRenderer::class)->renderInvoiceHeader($pdf, $invoice, $organization);

        $this->assertContains([125.0, 60.0 - InvoicePdfStyle::LETTER_RETURN_ADDRESS_GAP], $pdf->positions);
        $this->assertContains([125.0, 60.0], $pdf->positions);
        $this->assertNotContains([(float) InvoicePdfStyle::CUSTOMER_X, (float) InvoicePdfStyle::LETTER_RETURN_ADDRESS_Y], $pdf->positions);
    }

    public function test_renders_the_saved_invoice_address_instead_of_the_current_contact(): void
    {
        $organization = new Organization([
            'name' => 'Sender GmbH',
            'address' => 'Senderstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);
        $customer = new Contact([
            'salutation' => 'Madame',
            'name' => 'Updated recipient',
            'address' => 'New Street 9',
            'postal_code' => '8000',
            'city' => 'Zürich',
            'country' => 'CH',
            'country_name' => 'Schweiz',
        ]);
        $invoice = new Invoice([
            'type' => InvoiceType::Invoice,
            'issue_date' => Carbon::parse('2026-01-15'),
            'due_date' => Carbon::parse('2026-02-15'),
            'currency' => 'CHF',
            'customer_snapshot' => [
                'salutation' => 'Monsieur',
                'name' => 'Maël Exemple',
                'email' => null,
                'address' => "Rue de l'Exemple 10",
                'postal_code' => '2000',
                'city' => 'Neuchâtel',
                'country' => 'CH',
                'country_name' => 'Suisse',
                'vat_number' => null,
            ],
        ]);
        $invoice->setRelation('customer', $customer);

        $this->assertSame([
            'Monsieur',
            'Maël Exemple',
            "Rue de l'Exemple 10",
            '2000 Neuchâtel',
            'Suisse',
        ], $this->renderCustomerAddress($invoice, $organization));
    }

    public function test_keeps_the_entered_country_name_verbatim_without_inferring_a_country(): void
    {
        $customer = new Contact([
            'name' => 'Recipient AG',
            'country' => 'CH',
            'country_name' => 'Confédération suisse',
        ]);
        $invoice = new Invoice(['issue_date' => '2026-01-15']);
        $invoice->setRelation('customer', $customer);
        $organization = new Organization(['name' => 'Sender GmbH']);

        $this->assertSame(['Recipient AG', 'Confédération suisse'], $this->renderCustomerAddress($invoice, $organization));

        $customer->country_name = null;

        $this->assertSame(['Recipient AG'], $this->renderCustomerAddress($invoice, $organization));
    }

    public function test_renders_the_snapshot_when_the_contact_is_unavailable(): void
    {
        $invoice = new Invoice([
            'issue_date' => '2026-01-15',
            'customer_snapshot' => [
                'salutation' => 'Madame',
                'name' => 'Archived recipient',
                'email' => null,
                'address' => 'Old Street 1',
                'postal_code' => '1000',
                'city' => 'Lausanne',
                'country' => 'CH',
                'country_name' => 'Suisse',
                'vat_number' => null,
            ],
        ]);
        $invoice->setRelation('customer', null);
        $organization = new Organization(['name' => 'Sender GmbH']);

        $this->assertSame([
            'Madame', 'Archived recipient', 'Old Street 1', '1000 Lausanne', 'Suisse',
        ], $this->renderCustomerAddress($invoice, $organization));

        $snapshot = $invoice->customer_snapshot;
        unset($snapshot['salutation'], $snapshot['country_name']);
        $invoice->customer_snapshot = $snapshot;

        $this->assertSame([
            'Archived recipient', 'Old Street 1', '1000 Lausanne',
        ], $this->renderCustomerAddress($invoice, $organization));
    }

    public function test_renders_a_light_gald_copyright_footer_with_page_numbers(): void
    {
        $cells = $this->renderFooterCells(new Organization(['invoice_show_branding' => true]));

        $this->assertContains('© '.now()->year.' Gäld', $cells);
        $this->assertContains('1/2', $cells);
    }

    public function test_footer_credit_can_be_turned_off(): void
    {
        $cells = $this->renderFooterCells(new Organization(['invoice_show_branding' => false]));

        $this->assertNotContains('© '.now()->year.' Gäld', $cells);
        $this->assertContains('1/2', $cells);
    }

    /** @return array<int, string> */
    private function renderFooterCells(Organization $organization): array
    {
        $tcpdf = new class extends TCPDF
        {
            /** @var array<int, string> */
            public array $cells = [];

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M'): void
            {
                $this->cells[] = (string) $txt;

                parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();

        app(InvoicePdfRenderer::class)->renderFooter($tcpdf, $organization, 1, 2);

        return $tcpdf->cells;
    }

    /** @return list<string> */
    private function renderCustomerAddress(Invoice $invoice, Organization $organization): array
    {
        $tcpdf = new class extends TCPDF
        {
            /** @var list<string> */
            public array $customerAddress = [];

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M'): void
            {
                if ($this->GetX() === (float) InvoicePdfStyle::CUSTOMER_X
                    && $this->GetY() >= InvoicePdfStyle::CUSTOMER_INFO_Y
                    && $this->GetY() < InvoicePdfStyle::INVOICE_TITLE_Y) {
                    $this->customerAddress[] = (string) $txt;
                }

                parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();

        app(InvoicePdfRenderer::class)->renderInvoiceHeader($tcpdf, $invoice, $organization);

        return $tcpdf->customerAddress;
    }

    public function test_country_and_payment_terms_are_written_out(): void
    {
        $renderer = app(InvoicePdfRenderer::class)->setLocale('de');

        $this->assertSame('Schweiz', $renderer->countryName('CH'));
        $this->assertSame('Deutschland', $renderer->countryName('de'));
        $this->assertSame('XX', $renderer->countryName('XX'));
        $this->assertSame('15 Tage', $renderer->paymentTermsLabel('15'));
        $this->assertSame('netto 30', $renderer->paymentTermsLabel('netto 30'));
    }

    public function test_classic_header_spells_out_the_country_without_the_canton_code(): void
    {
        $organization = new Organization([
            'name' => 'Club', 'address' => 'Husmatt 1', 'postal_code' => '6424', 'city' => 'Lauerz',
            'country' => 'CH', 'canton' => 'SZ',
        ]);
        $invoice = $this->letterInvoice();

        $cells = $this->renderHeaderCells($organization, $invoice);

        $this->assertContains('Schweiz', $cells);
        $this->assertEmpty(array_filter($cells, fn (string $cell) => str_contains($cell, '—')));
        $this->assertNotEmpty(array_filter($cells, fn (string $cell) => str_contains($cell, 'Zahlungsbedingungen: 15 Tage')));
    }

    public function test_letter_header_has_return_address_place_and_date_and_details(): void
    {
        $organization = new Organization([
            'name' => 'this:matters GmbH', 'address' => 'Hasen 64', 'postal_code' => '6424', 'city' => 'Lauerz',
            'country' => 'CH', 'phone' => '041 000 00 00', 'contact_email' => 'hello@example.ch', 'website' => 'www.example.ch',
            'invoice_pdf_template' => InvoicePdfTemplate::Letter,
        ]);

        $cells = $this->renderHeaderCells($organization, $this->letterInvoice());

        $this->assertContains('this:matters GmbH · Hasen 64 · 6424 Lauerz', $cells);
        $this->assertContains('Lauerz, 30.11.2026', $cells);
        $this->assertContains('Tel. 041 000 00 00', $cells);
        $this->assertContains('www.example.ch', $cells);
        $this->assertContains('Rechnungsdatum', $cells);
        $this->assertContains('15 Tage', $cells);
        $this->assertContains('Deutschland', $cells, 'foreign recipients get the country spelled out');
    }

    public function test_letter_footer_shows_contact_bank_and_vat_details(): void
    {
        $organization = new Organization([
            'name' => 'this:matters GmbH', 'address' => 'Hasen 64', 'postal_code' => '6424', 'city' => 'Lauerz',
            'phone' => '041 000 00 00', 'vat_number' => 'CHE-123.456.789 MWST',
            'invoice_pdf_template' => InvoicePdfTemplate::Letter, 'invoice_show_branding' => false,
        ]);
        $paymentDetails = ['bank_name' => 'PostFinance', 'iban' => 'CH9300762011623852957', 'bic' => 'POFICHBEXXX'];

        $tcpdf = $this->recordingPdf();
        app(InvoicePdfRenderer::class)->setLocale('de')->renderFooter($tcpdf, $organization, 1, 2, $paymentDetails);

        $this->assertContains('IBAN CH93 0076 2011 6238 5295 7', $tcpdf->cells);
        $this->assertContains('BIC POFICHBEXXX', $tcpdf->cells);
        $this->assertContains('MWST-Nr. CHE-123.456.789 MWST', $tcpdf->cells);
        $this->assertContains('Tel. 041 000 00 00', $tcpdf->cells);
        $this->assertContains('Seite 1/2', $tcpdf->cells);
        $this->assertNotContains('© '.now()->year.' Gäld', $tcpdf->cells);
    }

    private function letterInvoice(): Invoice
    {
        $invoice = new Invoice([
            'type' => InvoiceType::Invoice,
            'number' => 'INV-2026-004',
            'issue_date' => Carbon::parse('2026-11-30'),
            'due_date' => Carbon::parse('2026-12-15'),
            'payment_terms' => '15',
            'currency' => 'EUR',
        ]);
        $invoice->setRelation('customer', new Contact([
            'name' => 'Kunde GmbH', 'address' => 'Hauptstrasse 1', 'postal_code' => '10115', 'city' => 'Berlin', 'country' => 'DE',
        ]));

        return $invoice;
    }

    /** @return array<int, string> */
    private function renderHeaderCells(Organization $organization, Invoice $invoice): array
    {
        $tcpdf = $this->recordingPdf();
        app(InvoicePdfRenderer::class)->setLocale('de')->renderInvoiceHeader($tcpdf, $invoice, $organization);

        return $tcpdf->cells;
    }

    private function recordingPdf(): TCPDF
    {
        $tcpdf = new class extends TCPDF
        {
            /** @var array<int, string> */
            public array $cells = [];

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M'): void
            {
                $this->cells[] = (string) $txt;

                parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();

        return $tcpdf;
    }
}
