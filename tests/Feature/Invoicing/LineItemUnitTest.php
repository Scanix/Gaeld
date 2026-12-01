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
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\Enums\InvoiceLineUnit;
use App\Domains\Invoicing\Models\Invoice;
use Com\Tecnick\Pdf\Parser\Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_unit_labels_exist_in_every_locale_without_fallback(): void
    {
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            foreach (InvoiceLineUnit::cases() as $unit) {
                $this->assertTrue(Lang::hasForLocale('app.unit_'.$unit->value, $locale), "{$locale}: {$unit->value}");
                $this->assertTrue(Lang::hasForLocale('app.unit_short_'.$unit->value, $locale), "{$locale}: {$unit->value}");
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function localizedWeeks(): array
    {
        return [
            'english' => ['en', 'wk'],
            'german' => ['de', 'Wo.'],
            'french' => ['fr', 'sem.'],
            'italian' => ['it', 'sett.'],
        ];
    }

    #[DataProvider('localizedWeeks')]
    public function test_pdf_prints_local_units_alongside_discounted_and_unitless_lines(string $locale, string $weekLabel): void
    {
        $this->org->update(['legal_name' => 'Example SA', 'address' => 'Rue du Lac 1', 'postal_code' => '1200', 'city' => 'Genève', 'country' => 'CH']);
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => '2.50', 'unit' => 'WEE', 'unit_price' => '40', 'discount_percent' => 10, 'vat_rate_id' => $this->vatRate->id],
            ['description' => 'Flooring', 'quantity' => '3.25', 'unit' => 'MTK', 'unit_price' => 4],
            ['description' => 'Delivery', 'quantity' => 1, 'unit_price' => 5],
        ]);
        $invoice->update(['qr_iban' => 'CH9300762011623852957']);
        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);
        $this->assertSame('115.29', $invoice->total);
        $pdf = app(GenerateQrInvoicePdfAction::class)->execute($invoice, $this->org, $locale);

        [, $objects] = (new Parser)->parse($pdf);
        $streams = collect($objects)->collapse()->where(0, 'stream')->pluck('3.0')->implode("\n");
        preg_match_all('/\(([^()]*)\) Tj/', $streams, $cells);
        $text = mb_convert_encoding(implode('|', $cells[1]), 'UTF-8', 'Windows-1252');
        $this->assertStringContainsString("Consulting|2.50 {$weekLabel}|40.00|10%|8.10%|90.00", $text);
        $this->assertStringContainsString('Flooring|3.25 m²|4.00|-|13.00', $text);
        $this->assertStringContainsString('Delivery|1.00|5.00|-|5.00', $text);
        $this->assertStringContainsString('115.29', $text);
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
