<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CancelInvoiceAction;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\DuplicateInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\Actions\UpdatePaymentDateAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Enums\PaymentMethod;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Services\InvoiceAccountingService;
use App\Support\Money;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class InvoiceFlowTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Contact $customer;

    private VatRate $vatRate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        Account::create([
            'organization_id' => $this->org->id,
            'code' => '1100',
            'name' => 'Accounts Receivable',
            'type' => AccountType::Asset->value,
        ]);

        Account::create([
            'organization_id' => $this->org->id,
            'code' => '3000',
            'name' => 'Revenue',
            'type' => AccountType::Revenue->value,
        ]);

        Account::create([
            'organization_id' => $this->org->id,
            'code' => '1020',
            'name' => 'Bank',
            'type' => AccountType::Asset->value,
        ]);

        Account::create([
            'organization_id' => $this->org->id,
            'code' => '2200',
            'name' => 'VAT Output',
            'type' => AccountType::Liability->value,
        ]);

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

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function createInvoice(array $overrides = [], array $lines = []): Invoice
    {
        $action = app(CreateInvoiceAction::class);

        $data = array_merge([
            'customer_id' => $this->customer->id,
            'number' => 'INV-2026-001',
            'issue_date' => '2026-03-16',
            'due_date' => '2026-04-15',
        ], $overrides);

        return $action->execute(new CreateInvoiceData(
            organizationId: $this->org->id,
            customerId: $data['customer_id'],
            number: $data['number'],
            issueDate: $data['issue_date'],
            dueDate: $data['due_date'],
            currency: $data['currency'] ?? 'CHF',
            notes: $data['notes'] ?? null,
            paymentTerms: $data['payment_terms'] ?? null,
            lines: array_map(
                fn (array $l) => InvoiceLineData::fromArray($l),
                $lines ?: [[
                    'description' => 'Web Development',
                    'quantity' => 10,
                    'unit_price' => 150.00,
                    'vat_rate_id' => $this->vatRate->id,
                ]]
            ),
            taxTreatment: InvoiceTaxTreatment::tryFrom($data['tax_treatment'] ?? 'standard')
                ?? InvoiceTaxTreatment::Standard,
        ));
    }

    public function test_reverse_charge_requires_an_eu_vat_customer_and_excludes_swiss_vat(): void
    {
        $this->customer->update([
            'country' => 'DE',
            'vat_number' => 'DE123456789',
        ]);

        $invoice = $this->createInvoice(['tax_treatment' => 'reverse_charge']);

        $this->assertSame(InvoiceTaxTreatment::ReverseCharge, $invoice->tax_treatment);
        $this->assertSame('0.00', $invoice->vat_amount);
        $this->assertNull($invoice->lines->first()->vat_rate_id);
        $this->assertSame('1500.00', $invoice->total);

        $posted = app(FinalizeInvoiceAction::class)->execute($invoice);

        $this->assertTrue($posted->journalEntry->isBalanced());
        $this->assertFalse($posted->journalEntry->lines->load('account')->contains(
            fn ($line) => $line->account?->code === '2200',
        ));
        $this->assertDatabaseCount('vat_entries', 0);
    }

    public function test_eur_invoice_is_booked_in_the_organization_currency(): void
    {
        ExchangeRate::create([
            'organization_id' => $this->org->id,
            'currency_from' => 'EUR',
            'currency_to' => 'CHF',
            'rate' => '0.95000000',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);

        $invoice = $this->createInvoice(['currency' => 'EUR', 'number' => 'INV-EUR-001']);

        $this->assertSame('EUR', $invoice->currency);
        $this->assertSame('1621.50', $invoice->total);

        $posted = app(FinalizeInvoiceAction::class)->execute($invoice);
        $receivable = $posted->journalEntry->lines->firstWhere('description', 'Accounts Receivable');

        $this->assertNotNull($receivable);
        $this->assertSame('1540.43', $receivable->debit);
        $this->assertSame('0.00', $receivable->credit);
        $this->assertStringContainsString('1621.50 EUR @ 0.95000000 CHF', $posted->journalEntry->description);
    }

    private function createForeignPaymentInvoice(bool $legacyUnconverted = false): Invoice
    {
        ExchangeRate::create([
            'organization_id' => $this->org->id, 'currency_from' => 'EUR', 'currency_to' => 'CHF',
            'rate' => $legacyUnconverted ? '1.00000000' : '0.95000000', 'date' => '2026-03-01', 'source' => 'manual',
        ]);
        Account::create([
            'organization_id' => $this->org->id, 'code' => '6900',
            'name' => 'Financial Expenses', 'type' => AccountType::Expense->value,
        ]);

        $invoice = app(FinalizeInvoiceAction::class)->execute($this->createInvoice(['currency' => 'EUR'], [[
            'description' => 'Consulting', 'quantity' => 1, 'unit_price' => '100.01', 'vat_rate_id' => $this->vatRate->id,
        ]]));
        if ($legacyUnconverted) {
            ExchangeRate::query()->update(['rate' => '0.95000000']);
        }

        return $invoice;
    }

    public function test_foreign_full_payment_clears_the_booked_receivable_including_rounding(): void
    {
        $invoice = $this->createForeignPaymentInvoice();
        $payment = app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: '108.11', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
        $lines = $payment->journalEntry->lines;
        $this->assertSame('102.71', $lines->firstWhere('description', 'Clear receivable')->credit);
        $this->assertSame('102.70', $lines->firstWhere('description', 'Bank deposit')->debit);
        $this->assertSame('0.01', $lines->firstWhere('description', 'Realized exchange difference')->debit);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_foreign_partial_payments_preserve_booked_value_after_historical_rate_changes(): void
    {
        $invoice = $this->createForeignPaymentInvoice();
        ExchangeRate::query()->update(['rate' => '1.00000000']);
        $service = app(InvoiceAccountingService::class);
        $first = $service->recordPayment($invoice, new RecordPaymentData(
            amount: '50.00', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
        $last = $service->recordPayment($invoice, new RecordPaymentData(
            amount: '58.11', paymentDate: '2026-04-02', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
        $firstCredit = $first->journalEntry->lines->firstWhere('description', 'Clear receivable')->credit;
        $lastCredit = $last->journalEntry->lines->firstWhere('description', 'Clear receivable')->credit;
        $this->assertSame('102.71', bcadd($firstCredit, $lastCredit, 2));
        $this->assertSame('50.00', $first->journalEntry->lines->firstWhere('description', 'Bank deposit')->debit);
        $this->assertSame('2.50', $first->journalEntry->lines->firstWhere('description', 'Realized exchange difference')->credit);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_foreign_payment_uses_payment_date_rate_after_original_rate_is_deleted(): void
    {
        $invoice = $this->createForeignPaymentInvoice();
        ExchangeRate::query()->delete();
        ExchangeRate::create([
            'organization_id' => $this->org->id, 'currency_from' => 'EUR', 'currency_to' => 'CHF',
            'rate' => '1.00000000', 'date' => '2026-04-01', 'source' => 'manual',
        ]);
        $payment = app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: '108.11', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
        $this->assertSame('102.71', $payment->journalEntry->lines->firstWhere('description', 'Clear receivable')->credit);
        $this->assertSame('108.11', $payment->journalEntry->lines->firstWhere('description', 'Bank deposit')->debit);
    }

    public function test_legacy_foreign_invoice_uses_its_original_unconverted_ledger_value(): void
    {
        $invoice = $this->createForeignPaymentInvoice(legacyUnconverted: true);
        $payment = app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: '108.11', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
        $this->assertSame('108.11', $payment->journalEntry->lines->firstWhere('description', 'Clear receivable')->credit);
        $this->assertSame('102.70', $payment->journalEntry->lines->firstWhere('description', 'Bank deposit')->debit);
    }

    public function test_foreign_payment_without_settlement_rate_fails_without_writing(): void
    {
        $invoice = $this->createForeignPaymentInvoice();
        ExchangeRate::query()->delete();
        $count = JournalEntry::count();
        try {
            app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
                amount: '108.11', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
            ));
            $this->fail('Expected missing exchange rate to reject payment.');
        } catch (InvalidPaymentException $exception) {
            $this->assertStringContainsString('exchange rate', $exception->getMessage());
        }
        $this->assertSame($count, JournalEntry::count());
        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_foreign_payment_without_exchange_difference_account_fails_without_writing(): void
    {
        $invoice = $this->createForeignPaymentInvoice();
        Account::where('code', '6900')->delete();
        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('6900');
        app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: '108.11', paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
        ));
    }

    public function test_foreign_invoice_without_an_exchange_rate_is_not_posted(): void
    {
        $invoice = $this->createInvoice(['currency' => 'EUR', 'number' => 'INV-EUR-002']);

        $this->expectException(DomainException::class);

        app(FinalizeInvoiceAction::class)->execute($invoice);
    }

    public function test_finalized_invoice_rejects_a_soft_deleted_customer(): void
    {
        $deletedCustomer = Contact::create([
            'organization_id' => $this->org->id,
            'name' => 'Deleted Customer AG',
        ]);
        $deletedCustomer->delete();

        $response = $this->actAsOrg()->post(route('invoices.store'), [
            'customer_id' => $deletedCustomer->id,
            'issue_date' => '2026-03-16',
            'due_date' => '2026-04-15',
            'finalize' => true,
            'lines' => [[
                'description' => 'Consulting',
                'quantity' => 1,
                'unit_price' => 150.00,
                'vat_rate_id' => $this->vatRate->id,
            ]],
        ]);

        $response->assertSessionHasErrors('customer_id');
    }

    public function test_standard_invoice_can_have_no_vat_when_each_line_has_no_rate(): void
    {
        $invoice = $this->createInvoice(lines: [[
            'description' => 'VAT-exempt service',
            'quantity' => 1,
            'unit_price' => 150.00,
            'vat_rate_id' => '',
        ]]);

        $this->assertSame(InvoiceTaxTreatment::Standard, $invoice->tax_treatment);
        $this->assertNull($invoice->lines->first()->vat_rate_id);
        $this->assertSame('0.00', $invoice->vat_amount);
        $this->assertSame('150.00', $invoice->total);
    }

    public function test_reverse_charge_rejects_a_non_eu_customer_or_missing_vat_number(): void
    {
        $this->customer->update(['country' => 'CH', 'vat_number' => null]);

        $this->expectException(ValidationException::class);

        $this->createInvoice(['tax_treatment' => 'reverse_charge']);
    }

    public function test_duplicate_preserves_reverse_charge_treatment(): void
    {
        $this->customer->update([
            'country' => 'DE',
            'vat_number' => 'DE123456789',
        ]);

        $invoice = $this->createInvoice(['tax_treatment' => 'reverse_charge']);
        $duplicate = app(DuplicateInvoiceAction::class)->execute($invoice);

        $this->assertSame(InvoiceTaxTreatment::ReverseCharge, $duplicate->tax_treatment);
        $this->assertSame('0.00', $duplicate->vat_amount);
        $this->assertNull($duplicate->lines->first()->vat_rate_id);
    }

    public function test_complete_invoice_flow(): void
    {
        // 1. Create invoice
        $invoice = $this->createInvoice();

        $this->assertEquals(InvoiceStatus::Draft, $invoice->status);
        $this->assertEquals('1500.00', $invoice->subtotal);

        // 2. Finalize invoice (posts to ledger)
        $finalizeAction = app(FinalizeInvoiceAction::class);
        $invoice = $finalizeAction->execute($invoice);

        $this->assertEquals(InvoiceStatus::Sent, $invoice->status);
        $this->assertNotNull($invoice->journal_entry_id);
        $this->assertTrue($invoice->journalEntry->isBalanced());

        // 3. Record full payment
        $accountingService = app(InvoiceAccountingService::class);
        $payment = $accountingService->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $invoice->total,
            paymentDate: '2026-04-01',
            paymentMethod: PaymentMethod::Bank,
            reference: null,
        ));

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::Paid, $invoice->status);
        $this->assertEquals((float) $invoice->total, (float) $payment->amount);
        $this->assertNotNull($payment->journal_entry_id);
    }

    public function test_payment_date_can_be_corrected_with_a_traceable_ledger_reversal(): void
    {
        $invoice = $this->createInvoice(['number' => 'INV-2026-DATE']);
        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);

        $payment = app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $invoice->total,
            paymentDate: '2026-04-01',
            paymentMethod: PaymentMethod::Bank,
            reference: null,
        ));
        $originalJournalEntryId = $payment->journal_entry_id;

        $updatedPayment = app(UpdatePaymentDateAction::class)->execute(
            $invoice,
            $payment,
            '2026-04-15',
        );

        $this->assertSame('2026-04-15', $updatedPayment->payment_date->toDateString());
        $this->assertNotSame($originalJournalEntryId, $updatedPayment->journal_entry_id);
        $this->assertSame((string) $invoice->total, (string) $updatedPayment->amount);
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertDatabaseHas('journal_entries', [
            'organization_id' => $this->org->id,
            'reference' => 'REV-PAY-INV-2026-DATE-1',
            'type' => 'payment_date_correction',
            'is_posted' => true,
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $updatedPayment->journal_entry_id,
            'date' => '2026-04-15',
            'is_posted' => true,
        ]);
    }

    public function test_payment_date_can_be_corrected_through_the_invoice_page(): void
    {
        $invoice = $this->createInvoice(['number' => 'INV-2026-HTTP-DATE']);
        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);
        $payment = app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $invoice->total,
            paymentDate: '2026-04-01',
            paymentMethod: PaymentMethod::Bank,
            reference: null,
        ));

        $response = $this->actAsOrg()->patch(
            route('invoices.payments.date', [$invoice, $payment]),
            ['payment_date' => '2026-04-15'],
        );

        $response->assertRedirect(route('invoices.show', $invoice));
        $response->assertSessionHas('success', __('app.payment_date_updated'));
        $this->assertSame('2026-04-15', $payment->refresh()->payment_date->toDateString());
    }

    public function test_zero_total_invoice_cannot_be_finalized(): void
    {
        $invoice = $this->createInvoice(lines: [[
            'description' => 'Free line',
            'quantity' => 1,
            'unit_price' => 0,
            'vat_rate_id' => $this->vatRate->id,
        ]]);

        $response = $this->actAsOrg()
            ->from(route('invoices.show', $invoice))
            ->post(route('invoices.finalize', $invoice));

        $response->assertRedirect(route('invoices.show', $invoice));
        $response->assertSessionHas('error', __('app.invoice_total_must_not_be_zero'));
        $this->assertSame(InvoiceStatus::Draft, $invoice->refresh()->status);
        $this->assertNull($invoice->journal_entry_id);
    }

    public function test_zero_total_invoice_is_rejected_before_immediate_finalization(): void
    {
        $response = $this->actAsOrg()->post(route('invoices.store'), [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-03-16',
            'due_date' => '2026-04-15',
            'finalize' => true,
            'lines' => [[
                'description' => 'Free line',
                'quantity' => 1,
                'unit_price' => 0,
                'vat_rate_id' => $this->vatRate->id,
            ]],
        ]);

        $response->assertSessionHasErrors([
            'lines' => __('app.invoice_total_must_be_positive'),
        ]);
        $this->assertDatabaseMissing('invoices', [
            'organization_id' => $this->org->id,
        ]);
    }

    public function test_discounted_invoice_posts_a_balanced_journal_entry(): void
    {
        $invoice = $this->createInvoice(lines: [
            [
                'description' => 'Service A',
                'quantity' => 1,
                'unit_price' => 180.00,
                'vat_rate_id' => '',
            ],
            [
                'description' => 'Service B',
                'quantity' => 1,
                'unit_price' => 190.00,
                'vat_rate_id' => '',
            ],
            [
                'description' => 'Friendly discount',
                'quantity' => 1,
                'unit_price' => 20.00,
                'type' => 'discount',
                'discount_type' => 'flat',
                'vat_rate_id' => '',
            ],
        ]);

        $this->assertSame('350.00', $invoice->total);

        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);

        $this->assertEquals(InvoiceStatus::Sent, $invoice->status);
        $this->assertTrue($invoice->journalEntry->isBalanced());
    }

    #[DataProvider('mixedDiscountCases')]
    public function test_mixed_vat_discount_groups_keep_receivables_and_tax_signed(bool $taxableDiscount, bool $creditNote): void
    {
        $invoice = $this->createInvoice(lines: [
            ['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'vat_rate_id' => $taxableDiscount ? null : $this->vatRate->id],
            ['description' => 'Discount', 'quantity' => 1, 'unit_price' => '10.00', 'type' => 'discount', 'discount_type' => 'flat', 'vat_rate_id' => $taxableDiscount ? $this->vatRate->id : null],
        ]);
        $total = $taxableDiscount ? '89.19' : '98.10';
        $this->assertSame($total, $invoice->total);
        if ($creditNote) {
            $invoice->update(['type' => InvoiceType::CreditNote, 'total' => '-'.$total]);
        }
        $posted = app(InvoiceAccountingService::class)->postToLedger($invoice);
        $receivable = $posted->journalEntry->lines->firstWhere('description', 'Accounts Receivable');
        $this->assertSame($total, $creditNote ? $receivable->credit : $receivable->debit);
        $this->assertSame('0.00', $creditNote ? $receivable->debit : $receivable->credit);
        $this->assertTrue($posted->journalEntry->isBalanced());
        $discountLine = $posted->journalEntry->lines->first(fn ($line) => $line->description !== 'Accounts Receivable'
            && ($creditNote ? $line->credit : $line->debit) === '10.00');
        $this->assertNotNull($discountLine);
        $tax = VatEntry::where('journal_entry_id', $posted->journal_entry_id)->firstOrFail();
        $expectedTax = $taxableDiscount ? '-0.81' : '8.10';
        $this->assertSame($creditNote ? Money::negate($expectedTax) : $expectedTax, $tax->vat_amount);
        if (! $creditNote) {
            $payment = app(InvoiceAccountingService::class)->recordPayment($posted, new RecordPaymentData(
                amount: $total, paymentDate: '2026-04-01', paymentMethod: PaymentMethod::Bank, reference: null,
            ));
            $this->assertSame($receivable->debit, $payment->journalEntry->lines->firstWhere('description', 'Clear receivable')->credit);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function mixedDiscountCases(): array
    {
        return [
            'untaxed discount' => [false, false],
            'taxed discount' => [true, false],
            'untaxed discount credit note' => [false, true],
            'taxed discount credit note' => [true, true],
        ];
    }

    public function test_invoice_keeps_customer_snapshot_after_contact_address_changes(): void
    {
        $this->customer->update([
            'address' => 'Old Street 1',
            'postal_code' => '1000',
            'city' => 'Lausanne',
            'country' => 'CH',
        ]);

        $invoice = $this->createInvoice();

        $this->customer->update([
            'address' => 'New Street 9',
            'postal_code' => '8000',
            'city' => 'Zürich',
        ]);

        $invoice->refresh();

        $this->assertSame('Old Street 1', $invoice->customer_snapshot['address']);
        $this->assertSame('1000', $invoice->customer_snapshot['postal_code']);
        $this->assertSame('Lausanne', $invoice->customer_snapshot['city']);
    }

    public function test_partial_payment_flow(): void
    {
        $invoice = $this->createInvoice();

        $finalizeAction = app(FinalizeInvoiceAction::class);
        $invoice = $finalizeAction->execute($invoice);

        // Pay half
        $total = (float) $invoice->total;
        $halfAmount = round($total / 2, 2);

        $accountingService = app(InvoiceAccountingService::class);
        $payment1 = $accountingService->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $halfAmount,
            paymentDate: '2026-04-01',
            paymentMethod: PaymentMethod::Bank,
            reference: null,
        ));

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::Sent, $invoice->status);
        $this->assertEquals(1, $invoice->payments()->count());

        // Pay remainder
        $remaining = (float) $invoice->amountDue();
        $payment2 = $accountingService->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $remaining,
            paymentDate: '2026-04-10',
            paymentMethod: PaymentMethod::Bank,
            reference: null,
        ));

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::Paid, $invoice->status);
        $this->assertEquals(2, $invoice->payments()->count());
        $this->assertTrue($invoice->isFullyPaid());
    }

    public function test_duplicate_uses_the_payment_terms_for_the_due_date(): void
    {
        $this->travelTo('2026-11-30 10:00:00');
        $this->org->update(['default_payment_terms_days' => 20]);

        $invoice = $this->createInvoice(['payment_terms' => '15']);
        $this->assertSame('2026-12-15', app(DuplicateInvoiceAction::class)->execute($invoice)->due_date->toDateString());

        $this->customer->update(['payment_terms' => '10']);
        $invoice = $this->createInvoice(['number' => 'INV-2026-002']);
        $this->assertSame('2026-12-10', app(DuplicateInvoiceAction::class)->execute($invoice)->due_date->toDateString(), 'customer terms when the invoice has none');

        $this->customer->update(['payment_terms' => null]);
        $invoice = $this->createInvoice(['number' => 'INV-2026-003']);
        $this->assertSame('2026-12-20', app(DuplicateInvoiceAction::class)->execute($invoice)->due_date->toDateString(), 'organization default last');
    }

    /** @return array<string, array{string, string|null, int, string}> */
    public static function duplicateTerms(): array
    {
        return [
            'numeric zero' => ['0', '7', 18, '2026-11-30'],
            'English prefix' => ['Net 15', null, 18, '2026-12-15'],
            'German or Italian prefix' => ['Netto 45', null, 18, '2027-01-14'],
            'French suffix' => ['30 jours net', null, 18, '2026-12-30'],
            'English suffix' => ['7 days', null, 18, '2026-12-07'],
            'German suffix' => ['5 Tage', null, 18, '2026-12-05'],
            'Italian suffix' => ['8 giorni', null, 18, '2026-12-08'],
            'custom text uses customer terms' => ['2% in 10 days, net 30', 'Net 12', 18, '2026-12-12'],
            'invalid terms use organization' => ['on delivery', 'as agreed', 18, '2026-12-18'],
            'unrepresentable day count uses organization' => [str_repeat('9', 24), null, 18, '2026-12-18'],
        ];
    }

    #[DataProvider('duplicateTerms')]
    public function test_duplicate_recognizes_unambiguous_terms_and_preserves_original(string $terms, ?string $customerTerms, int $defaultDays, string $expected): void
    {
        $this->travelTo('2026-11-30 10:00:00');
        $this->org->update(['default_payment_terms_days' => $defaultDays]);
        $this->customer->update(['payment_terms' => $customerTerms]);
        $invoice = $this->createInvoice(['payment_terms' => $terms]);

        $duplicate = app(DuplicateInvoiceAction::class)->execute($invoice);

        $this->assertSame($expected, $duplicate->due_date->toDateString());
        $this->assertSame($terms, $duplicate->payment_terms);
        $this->assertSame('2026-04-15', $invoice->fresh()->due_date->toDateString());
    }

    public function test_duplicate_invoice(): void
    {
        $invoice = $this->createInvoice();
        $action = app(DuplicateInvoiceAction::class);

        $duplicate = $action->execute($invoice);

        $this->assertEquals(InvoiceStatus::Draft, $duplicate->status);
        $this->assertNotEquals($invoice->id, $duplicate->id);
        $this->assertEquals($invoice->customer_id, $duplicate->customer_id);
        $this->assertEquals($invoice->lines()->count(), $duplicate->lines()->count());
        $this->assertNull($duplicate->journal_entry_id);
    }

    public function test_cancel_finalized_invoice_reverses_journal_entry(): void
    {
        // 1. Create and finalize
        $invoice = $this->createInvoice();
        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);

        $this->assertEquals(InvoiceStatus::Sent, $invoice->status);
        $this->assertNotNull($invoice->journal_entry_id);

        $originalRef = $invoice->journalEntry->reference;

        // 2. Cancel — should reverse the journal entry
        $invoice = app(CancelInvoiceAction::class)->execute($invoice);

        $this->assertEquals(InvoiceStatus::Cancelled, $invoice->status);

        // 3. Verify reversal entry exists
        $reversal = JournalEntry::where('organization_id', $this->org->id)
            ->where('reference', 'REV-'.$originalRef)
            ->first();

        $this->assertNotNull($reversal, 'Reversal journal entry should exist');
        $this->assertTrue($reversal->isBalanced());

        // 4. Verify AR balance nets to zero
        $ar = Account::where('organization_id', $this->org->id)->where('code', '1100')->first();
        $ledgerQuery = app(LedgerQueryService::class);
        $arBalance = $ledgerQuery->accountBalance($ar->id);
        $this->assertEquals('0.00', number_format((float) $arBalance, 2, '.', ''));
    }

    public function test_updating_invoice_with_duplicate_number_returns_validation_error(): void
    {
        $this->createInvoice(['number' => 'INV-2026-001']);
        $invoice2 = $this->createInvoice(['number' => 'INV-2026-002']);

        $payload = [
            'number' => 'INV-2026-001', // already taken by invoice1
            'issue_date' => '2026-05-01',
            'due_date' => '2026-05-31',
            'currency' => 'CHF',
            'lines' => [[
                'description' => 'Service',
                'quantity' => 1,
                'unit_price' => 100.00,
                'vat_rate_id' => $this->vatRate->id,
            ]],
        ];

        $response = $this->actAsOrg()
            ->put(route('invoices.update', $invoice2), $payload);

        $response->assertSessionHasErrors('number');
    }

    public function test_updating_invoice_keeping_its_own_number_succeeds(): void
    {
        $invoice = $this->createInvoice(['number' => 'INV-2026-001']);

        $payload = [
            'number' => 'INV-2026-001', // same invoice, should not conflict with itself
            'issue_date' => '2026-05-01',
            'due_date' => '2026-05-31',
            'currency' => 'CHF',
            'lines' => [[
                'description' => 'Updated service',
                'quantity' => 2,
                'unit_price' => 200.00,
                'vat_rate_id' => $this->vatRate->id,
            ]],
        ];

        $response = $this->actAsOrg()
            ->put(route('invoices.update', $invoice), $payload);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('invoices.show', $invoice));
    }

    public function test_create_invoice_regenerates_number_on_unique_collision(): void
    {
        // Simulate a race where the suggested number was already taken by a
        // concurrent insert between the form render and the store request.
        $this->createInvoice(['number' => 'INV-'.now()->year.'-001']);

        $second = $this->createInvoice(['number' => 'INV-'.now()->year.'-001']);

        $this->assertSame('INV-'.now()->year.'-002', $second->number);
        $this->assertSame(2, Invoice::where('organization_id', $this->org->id)->count());
    }

    public function test_create_invoice_does_not_rewrite_custom_number_on_collision(): void
    {
        $this->createInvoice(['number' => 'CUSTOM-ABC']);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->createInvoice(['number' => 'CUSTOM-ABC']);
    }
}
