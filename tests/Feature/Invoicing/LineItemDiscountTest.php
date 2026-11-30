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
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class LineItemDiscountTest extends TestCase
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

    public function test_net_amount_applies_percentage_with_half_up_rounding(): void
    {
        $this->assertSame('300.00', InvoiceLine::netAmount('2', '150.00'));
        $this->assertSame('270.00', InvoiceLine::netAmount('2', '150.00', '10'));
        // 3 × 33.33 = 99.99, minus 12.5 % = 87.49125 → 87.49
        $this->assertSame('87.49', InvoiceLine::netAmount('3', '33.33', '12.5'));
        $this->assertSame('0.00', InvoiceLine::netAmount('1', '80.00', '100'));
    }

    public function test_line_discount_reduces_amount_vat_and_totals(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 10, 'unit_price' => 150, 'discount_percent' => 10, 'vat_rate_id' => $this->vatRate->id],
            ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100, 'vat_rate_id' => $this->vatRate->id],
        ]);

        $lines = $invoice->lines()->orderBy('sort_order')->get();

        $this->assertSame('10.00', $lines[0]->discount_percent);
        $this->assertSame('1350.00', $lines[0]->amount);
        $this->assertSame('109.35', $lines[0]->vat_amount);
        $this->assertSame('0.00', $lines[1]->discount_percent);
        $this->assertSame('100.00', $lines[1]->amount);

        $this->assertSame('1450.00', $invoice->subtotal);
        $this->assertSame('117.45', $invoice->vat_amount);
        $this->assertSame('1567.45', $invoice->total);
    }

    public function test_percentage_discount_line_is_based_on_discounted_item_amounts(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 200, 'discount_percent' => 50],
            ['description' => 'Loyalty', 'quantity' => 1, 'unit_price' => 10, 'type' => 'discount', 'discount_type' => 'percentage'],
        ]);

        $this->assertSame('90.00', $invoice->subtotal);
    }

    public function test_discount_percent_is_ignored_for_discount_and_text_lines(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Item', 'quantity' => 1, 'unit_price' => 100],
            ['description' => 'Flat', 'quantity' => 1, 'unit_price' => 20, 'type' => 'discount', 'discount_type' => 'flat', 'discount_percent' => 50],
            ['description' => 'Note', 'quantity' => 0, 'unit_price' => 0, 'type' => 'text', 'discount_percent' => 50],
        ]);

        foreach ($invoice->lines as $line) {
            $this->assertSame('0.00', $line->discount_percent);
        }
        $this->assertSame('80.00', $invoice->subtotal);
    }

    public function test_finalized_discounted_invoice_posts_a_balanced_journal_entry(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 3, 'unit_price' => 33.33, 'discount_percent' => 12.5, 'vat_rate_id' => $this->vatRate->id],
        ]);

        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);

        $this->assertTrue($invoice->journalEntry->isBalanced());
        $this->assertSame('87.49', $invoice->subtotal);
    }

    public function test_duplicate_keeps_line_discounts_and_discount_lines(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 100, 'discount_percent' => 25],
            ['description' => 'Loyalty', 'quantity' => 1, 'unit_price' => 10, 'type' => 'discount', 'discount_type' => 'flat'],
        ]);

        $copy = app(DuplicateInvoiceAction::class)->execute($invoice);
        $lines = $copy->lines()->orderBy('sort_order')->get();

        $this->assertSame('25.00', $lines[0]->discount_percent);
        $this->assertSame(InvoiceLineType::Discount, $lines[1]->type);
        $this->assertSame('flat', $lines[1]->discount_type);
        $this->assertSame($invoice->subtotal, $copy->subtotal);
        $this->assertSame('140.00', $copy->subtotal);
    }

    public function test_credit_note_mirrors_discounted_line_amount(): void
    {
        $invoice = $this->createInvoice([
            ['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 100, 'discount_percent' => 25, 'vat_rate_id' => $this->vatRate->id],
        ]);
        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);

        $creditNote = app(CreateCreditNoteAction::class)->execute($invoice);

        $this->assertSame('-150.00', $creditNote->subtotal);
        $this->assertSame('-12.15', $creditNote->vat_amount);
    }

    public function test_store_rejects_discount_above_hundred_percent(): void
    {
        $this->actAsOrg()->post('/invoices', [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-03-16',
            'due_date' => '2026-04-15',
            'currency' => 'CHF',
            'lines' => [
                ['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100, 'discount_percent' => 120],
            ],
        ])->assertSessionHasErrors('lines.0.discount_percent');
    }
}
