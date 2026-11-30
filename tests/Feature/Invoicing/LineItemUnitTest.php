<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CreateCreditNoteAction;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\DuplicateInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\Enums\InvoiceLineUnit;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoicePdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use TCPDF;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class LineItemUnitTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Contact $customer;

    private VatRate $vatRate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        foreach ([
            ['1100', 'Accounts Receivable', AccountType::Asset],
            ['3000', 'Revenue', AccountType::Revenue],
            ['2200', 'VAT Output', AccountType::Liability],
        ] as [$code, $name, $type]) {
            Account::create([
                'organization_id' => $this->org->id,
                'code' => $code,
                'name' => $name,
                'type' => $type->value,
            ]);
        }

        $this->vatRate = VatRate::create([
            'organization_id' => $this->org->id,
            'name' => 'Standard',
            'rate' => 8.10,
            'code' => 'NORMAL',
            'is_default' => true,
        ]);

        $this->customer = Contact::create([
            'organization_id' => $this->org->id,
            'name' => 'Test Client AG',
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $lines */
    private function createInvoice(array $lines): Invoice
    {
        return app(CreateInvoiceAction::class)->execute(new CreateInvoiceData(
            organizationId: $this->org->id,
            customerId: $this->customer->id,
            number: 'INV-2026-001',
            issueDate: '2026-03-16',
            dueDate: '2026-04-15',
            currency: 'CHF',
            notes: null,
            paymentTerms: null,
            lines: array_map(fn (array $l) => InvoiceLineData::fromArray($l), $lines),
        ));
    }

    public function test_unit_is_stored_and_does_not_change_amounts(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 3.5, 'unit' => 'HUR', 'unit_price' => 150, 'vat_rate_id' => $this->vatRate->id],
            ['description' => 'Licence', 'quantity' => 2, 'unit_price' => 50],
        ]);

        $lines = $invoice->lines()->orderBy('sort_order')->get();
        $this->assertSame(InvoiceLineUnit::Hour, $lines[0]->unit);
        $this->assertNull($lines[1]->unit);
        $this->assertSame('625.00', $invoice->subtotal);
    }

    public function test_unit_is_ignored_on_discount_and_text_lines(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Item', 'quantity' => 1, 'unit' => 'H87', 'unit_price' => 100],
            ['description' => 'Flat', 'quantity' => 1, 'unit' => 'HUR', 'unit_price' => 20, 'type' => 'discount', 'discount_type' => 'flat'],
            ['description' => 'Note', 'quantity' => 0, 'unit' => 'HUR', 'unit_price' => 0, 'type' => 'text'],
        ]);

        $units = $invoice->lines()->orderBy('sort_order')->get()->map(fn ($l) => $l->unit)->all();
        $this->assertSame([InvoiceLineUnit::Piece, null, null], $units);
    }

    public function test_duplicate_and_credit_note_keep_the_unit(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 2, 'unit' => 'DAY', 'unit_price' => 800, 'vat_rate_id' => $this->vatRate->id],
        ]);

        $copy = app(DuplicateInvoiceAction::class)->execute($invoice);
        $this->assertSame(InvoiceLineUnit::Day, $copy->lines()->first()->unit);

        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);
        $creditNote = app(CreateCreditNoteAction::class)->execute($invoice);
        $this->assertSame(InvoiceLineUnit::Day, $creditNote->lines()->first()->unit);
    }

    public function test_unit_labels_exist_in_every_locale(): void
    {
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            foreach (InvoiceLineUnit::cases() as $unit) {
                $this->assertNotSame('app.unit_'.$unit->value, $unit->label($locale), "{$locale}: {$unit->value}");
                $this->assertNotSame('app.unit_short_'.$unit->value, $unit->shortLabel($locale), "{$locale}: {$unit->value}");
            }
        }
        $this->assertSame('Std.', InvoiceLineUnit::Hour->shortLabel('de'));
    }

    public function test_pdf_prints_the_unit_next_to_the_quantity(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 3, 'unit' => 'HUR', 'unit_price' => 150],
        ]);

        $tcpdf = new class('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF
        {
            /** @var list<string> */
            public array $cells = [];

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '', $stretch = 0, $ignore_min_height = false, $calign = 'T', $valign = 'M')
            {
                $this->cells[] = (string) $txt;
                parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
            }
        };
        $tcpdf->setPrintHeader(false);
        $tcpdf->setPrintFooter(false);
        $tcpdf->AddPage();
        app(InvoicePdfRenderer::class)->setLocale('de')->renderLineItems($tcpdf, $invoice->fresh('lines.vatRate'));

        $this->assertContains('3.00 Std.', $tcpdf->cells);
    }

    public function test_store_rejects_unknown_unit(): void
    {
        $this->actAsOrg()->post('/invoices', [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-03-16',
            'due_date' => '2026-04-15',
            'currency' => 'CHF',
            'lines' => [
                ['description' => 'Consulting', 'quantity' => 1, 'unit' => 'bananas', 'unit_price' => 100],
            ],
        ])->assertSessionHasErrors('lines.0.unit');
    }
}
