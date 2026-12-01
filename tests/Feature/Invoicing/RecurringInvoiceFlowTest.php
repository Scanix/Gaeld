<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Enums\RecurrenceFrequency;
use App\Domains\Invoicing\Jobs\GenerateRecurringInvoicesJob;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\RecurringInvoice;
use App\Domains\Invoicing\Services\InvoiceNumberGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class RecurringInvoiceFlowTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-15 08:00:00');

        $this->setUpOrganization();

        Account::create(['organization_id' => $this->org->id, 'code' => '1100', 'name' => 'Accounts Receivable', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->org->id, 'code' => '3000', 'name' => 'Revenue', 'type' => AccountType::Revenue->value]);
        Account::create(['organization_id' => $this->org->id, 'code' => '1020', 'name' => 'Bank', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->org->id, 'code' => '2200', 'name' => 'VAT Output', 'type' => AccountType::Liability->value]);
        Account::create(['organization_id' => $this->org->id, 'code' => '3900', 'name' => 'Rounding', 'type' => AccountType::Revenue->value]);

        $this->customer = Contact::create([
            'organization_id' => $this->org->id,
            'name' => 'Recurring Client AG',
            'email' => 'billing@client.ch',
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    //  CRUD via controller
    // ──────────────────────────────────────────────────────────────

    public function test_index_page_renders(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->org->id])
            ->get(route('invoices.recurring.index'));

        $response->assertStatus(200);
    }

    public function test_create_page_renders(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->org->id])
            ->get(route('invoices.recurring.create'));

        $response->assertStatus(200);
    }

    public function test_can_store_recurring_invoice(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->org->id])
            ->post(route('invoices.recurring.store'), [
                'customer_id' => $this->customer->id,
                'frequency' => 'monthly',
                'next_issue_date' => '2026-04-01',
                'end_date' => null,
                'template_data' => [
                    'currency' => 'CHF',
                    'notes' => 'Recurring service',
                    'lines' => [
                        ['description' => 'Monthly Support', 'quantity' => 1, 'unit_price' => '500.00'],
                    ],
                ],
            ]);

        $response->assertRedirect(route('invoices.recurring.index'));

        $this->assertDatabaseHas('recurring_invoices', [
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => 'monthly',
        ]);
    }

    public function test_store_validates_required_fields(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->org->id])
            ->post(route('invoices.recurring.store'), []);

        $response->assertSessionHasErrors(['customer_id', 'frequency', 'next_issue_date', 'template_data']);
    }

    public function test_can_update_recurring_invoice(): void
    {
        $recurring = RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-04-01',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Monthly Support', 'quantity' => 1, 'unit_price' => '500.00'],
                ],
            ],
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->org->id])
            ->put(route('invoices.recurring.update', $recurring), [
                'customer_id' => $this->customer->id,
                'frequency' => 'quarterly',
                'next_issue_date' => '2026-04-01',
                'end_date' => null,
                'template_data' => [
                    'currency' => 'CHF',
                    'lines' => [
                        ['description' => 'Quarterly Support', 'quantity' => 1, 'unit_price' => '1500.00'],
                    ],
                ],
                'is_active' => true,
            ]);

        $response->assertRedirect(route('invoices.recurring.index'));
        $this->assertDatabaseHas('recurring_invoices', [
            'id' => $recurring->id,
            'frequency' => 'quarterly',
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    //  Job: GenerateRecurringInvoicesJob
    // ──────────────────────────────────────────────────────────────

    public function test_job_generates_invoice_when_due(): void
    {
        RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-03-15',
            'template_data' => [
                'currency' => 'CHF',
                'payment_terms' => 'Net 7',
                'lines' => [
                    ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => '200.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => true,
        ]);

        $this->assertDatabaseCount('invoices', 0);

        app(GenerateRecurringInvoicesJob::class)->handle(
            app(CreateInvoiceAction::class),
            app(InvoiceNumberGenerator::class),
        );

        $this->assertDatabaseCount('invoices', 1);

        $invoice = Invoice::first();
        $this->assertSame('Net 7', $invoice->payment_terms);
        $this->assertSame('2026-04-14', $invoice->due_date->toDateString());
        $this->assertEquals($this->customer->id, $invoice->customer_id);
        $this->assertEquals($this->org->id, $invoice->organization_id);
    }

    public function test_generated_invoice_keeps_typed_template_lines_and_discounts(): void
    {
        RecurringInvoice::create([
            'organization_id' => $this->org->id, 'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly, 'next_issue_date' => '2026-03-15', 'is_active' => true,
            'template_data' => ['lines' => [
                ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => '100', 'discount_percent' => 20, 'unit' => 'MON'],
                ['description' => 'Volume', 'type' => 'discount', 'discount_type' => 'percentage', 'quantity' => 1, 'unit_price' => 10],
                ['description' => 'Thank you', 'type' => 'text'],
            ]],
        ]);
        app(GenerateRecurringInvoicesJob::class)->handle(app(CreateInvoiceAction::class), app(InvoiceNumberGenerator::class));
        $invoice = Invoice::sole();
        $this->assertSame('72.00', $invoice->total);
        $lines = $invoice->lines()->orderBy('sort_order')->get();
        $this->assertSame('20.00', $lines[0]->discount_percent);
        $this->assertSame('MON', $lines[0]->unit->value);
        $this->assertSame('percentage', $lines[1]->discount_type);
        $this->assertSame('text', $lines[2]->type->value);
    }

    public function test_retry_after_success_does_not_create_a_duplicate_invoice(): void
    {
        RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-03-15',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Hosting', 'quantity' => 1, 'unit_price' => '200.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => true,
        ]);

        $job = app(GenerateRecurringInvoicesJob::class);
        $job->handle(app(CreateInvoiceAction::class), app(InvoiceNumberGenerator::class));
        $job->handle(app(CreateInvoiceAction::class), app(InvoiceNumberGenerator::class));

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_job_advances_next_issue_date(): void
    {
        $recurring = RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-03-15',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => true,
        ]);

        app(GenerateRecurringInvoicesJob::class)->handle(
            app(CreateInvoiceAction::class),
            app(InvoiceNumberGenerator::class),
        );

        $recurring->refresh();
        $this->assertEquals('2026-04-15', $recurring->next_issue_date->toDateString());
        $this->assertTrue($recurring->is_active);
    }

    public function test_job_deactivates_when_end_date_reached(): void
    {
        $recurring = RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-03-15',
            'end_date' => '2026-03-20',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => true,
        ]);

        app(GenerateRecurringInvoicesJob::class)->handle(
            app(CreateInvoiceAction::class),
            app(InvoiceNumberGenerator::class),
        );

        $recurring->refresh();
        $this->assertFalse($recurring->is_active);
    }

    public function test_job_skips_inactive_recurring_invoices(): void
    {
        RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-03-15',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => false,
        ]);

        app(GenerateRecurringInvoicesJob::class)->handle(
            app(CreateInvoiceAction::class),
            app(InvoiceNumberGenerator::class),
        );

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_job_skips_not_yet_due_recurring_invoices(): void
    {
        RecurringInvoice::create([
            'organization_id' => $this->org->id,
            'customer_id' => $this->customer->id,
            'frequency' => RecurrenceFrequency::Monthly,
            'next_issue_date' => '2026-04-15',
            'template_data' => [
                'currency' => 'CHF',
                'lines' => [
                    ['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'sort_order' => 0],
                ],
            ],
            'is_active' => true,
        ]);

        app(GenerateRecurringInvoicesJob::class)->handle(
            app(CreateInvoiceAction::class),
            app(InvoiceNumberGenerator::class),
        );

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_requires_authentication(): void
    {
        $response = $this->get(route('invoices.recurring.index'));

        $response->assertRedirect();
    }
}
