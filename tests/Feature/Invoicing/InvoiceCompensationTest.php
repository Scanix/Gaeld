<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\FiscalYearStatus;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\LettrageLot;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\Actions\RecordPaymentAction;
use App\Domains\Invoicing\Actions\UpdatePaymentDateAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceTaxTreatment;
use App\Domains\Invoicing\Enums\PaymentMethod;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Domains\Invoicing\Services\InvoiceCompensationService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class InvoiceCompensationTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Contact $customer;

    private Account $receivable;

    private Account $advertising;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        $this->receivable = $this->createAccount('1100', 'Accounts Receivable', AccountType::Asset);
        $this->bank = $this->createAccount('1020', 'Bank', AccountType::Asset);
        $this->createAccount('3000', 'Revenue', AccountType::Revenue);
        $this->createAccount('2200', 'VAT Output', AccountType::Liability);
        $this->advertising = $this->createAccount('6600', 'Advertising', AccountType::Expense);

        $this->customer = Contact::create([
            'organization_id' => $this->org->id,
            'name' => 'Fanfare Cécilia',
        ]);
    }

    public function test_it_proposes_the_matching_existing_entry_for_the_invoice(): void
    {
        $invoice = $this->createSentInvoice();
        $entry = $this->postExistingOffset('COMP-INV-2026-001', '600.00');

        $candidates = app(InvoiceCompensationService::class)->candidates($invoice);

        $this->assertCount(1, $candidates);
        $this->assertSame($entry->id, $candidates[0]['journal_entry_id']);
        $this->assertSame('600.00', $candidates[0]['available_amount']);
        $this->assertSame('600.00', $candidates[0]['suggested_amount']);
        $this->assertTrue($candidates[0]['matches_reference']);
        $this->assertTrue($candidates[0]['matches_customer']);
        $this->assertTrue($candidates[0]['matches_amount']);
    }

    public function test_show_page_exposes_compensation_candidates_and_accounts(): void
    {
        $invoice = $this->createSentInvoice();
        $this->postExistingOffset('COMP-INV-2026-001', '600.00');

        $this->actAsOrg()->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('supportsCompensation', true)
                ->has('compensationCandidates', 1)
                ->where('compensationCandidates.0.reference', 'COMP-INV-2026-001')
                ->where('compensationAccounts', fn ($accounts) => collect($accounts)->pluck('code')->doesntContain('1100')));
    }

    public function test_matching_an_existing_entry_settles_the_invoice_without_a_new_entry(): void
    {
        $invoice = $this->createSentInvoice();
        $entry = $this->postExistingOffset('COMP-INV-2026-001', '600.00');
        $line = $this->receivableLine($entry);
        $entriesBefore = JournalEntry::count();

        $this->actAsOrg()->post(route('invoices.payment', $invoice), [
            'amount' => '600.00',
            'payment_date' => '2026-03-20',
            'payment_method' => 'compensation',
            'compensation_mode' => 'match',
            'transaction_line_id' => $line->id,
        ])->assertRedirect(route('invoices.show', $invoice))->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame('0.00', $invoice->amountDue());
        $this->assertSame($entriesBefore, JournalEntry::count());

        $payment = $invoice->payments()->sole();
        $this->assertSame(PaymentMethod::Compensation, $payment->payment_method);
        $this->assertSame($entry->id, $payment->journal_entry_id);
        $this->assertSame($line->id, $payment->matched_transaction_line_id);
        $this->assertSame('COMP-INV-2026-001', $payment->reference);

        $this->assertNotNull($line->fresh()->lettrage_key);
        $this->assertSame($line->fresh()->lettrage_key, $this->receivableLine($invoice->journalEntry)->lettrage_key);
        $this->assertSame([], app(InvoiceCompensationService::class)->candidates($invoice->fresh()));
    }

    public function test_partial_offset_then_bank_payment_settles_a_mixed_invoice(): void
    {
        $invoice = $this->createSentInvoice();
        $line = $this->receivableLine($this->postExistingOffset('COMP-INV-2026-001', '200.00'));

        $this->recordOffset($invoice, '200.00', transactionLineId: $line->id);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Sent, $invoice->status);
        $this->assertSame('400.00', $invoice->amountDue());

        app(RecordPaymentAction::class)->execute($invoice, new RecordPaymentData('400.00', '2026-03-25', PaymentMethod::Bank, null));

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame('0.00', $invoice->amountDue());
        $this->assertEqualsCanonicalizing(
            [PaymentMethod::Compensation, PaymentMethod::Bank],
            $invoice->payments->pluck('payment_method')->all(),
        );
    }

    public function test_a_partially_consumed_entry_keeps_its_remaining_amount_available(): void
    {
        $first = $this->createSentInvoice();
        $second = $this->createSentInvoice(number: 'INV-2026-002', amount: '300.00');
        $line = $this->receivableLine($this->postExistingOffset('COMP-FANFARE', '800.00'));

        $this->recordOffset($first, '600.00', transactionLineId: $line->id);

        $candidates = app(InvoiceCompensationService::class)->candidates($second);
        $this->assertSame('200.00', $candidates[0]['available_amount']);
        $this->assertSame('200.00', $candidates[0]['suggested_amount']);

        try {
            $this->recordOffset($second, '300.00', transactionLineId: $line->id);
            $this->fail('Expected the over-allocation to be rejected.');
        } catch (InvalidPaymentException $exception) {
            $this->assertStringContainsString('exceeds the amount still available', $exception->getMessage());
        }

        $this->recordOffset($second, '200.00', transactionLineId: $line->id);
        $this->assertSame('100.00', $second->fresh()->amountDue());
        $this->assertSame('800.00', (string) InvoicePayment::where('matched_transaction_line_id', $line->id)->sum('amount'));
    }

    public function test_the_same_entry_cannot_be_matched_twice(): void
    {
        $first = $this->createSentInvoice();
        $second = $this->createSentInvoice(number: 'INV-2026-002');
        $line = $this->receivableLine($this->postExistingOffset('COMP-INV-2026-001', '600.00'));

        $this->recordOffset($first, '600.00', transactionLineId: $line->id);

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('not compatible with this invoice or is already matched');

        $this->recordOffset($second, '600.00', transactionLineId: $line->id);
    }

    public function test_offset_cannot_exceed_the_amount_due(): void
    {
        $invoice = $this->createSentInvoice();
        $line = $this->receivableLine($this->postExistingOffset('COMP-INV-2026-001', '900.00'));

        $this->expectException(InvalidPaymentException::class);

        $this->recordOffset($invoice, '700.00', transactionLineId: $line->id);
    }

    public function test_incompatible_entries_are_neither_proposed_nor_matchable(): void
    {
        $invoice = $this->createSentInvoice();
        $bankPaid = $this->createSentInvoice(number: 'INV-2026-002');
        app(RecordPaymentAction::class)->execute($bankPaid, new RecordPaymentData('300.00', '2026-03-20', PaymentMethod::Bank, 'PAY-INV-2026-001'));

        $debitOnly = $this->postEntry('COMP-INV-2026-001-DEBIT', '600.00', debitAccount: $this->receivable, creditAccount: $this->advertising);
        $reversed = $this->postExistingOffset('COMP-INV-2026-001-REVERSED', '600.00');
        app(LedgerService::class)->postDraft(app(LedgerService::class)->reverseEntry($reversed));

        $otherOrg = Organization::factory()->create();
        app(CurrentOrganization::class)->set($otherOrg);
        $otherReceivable = $this->createAccount('1100', 'AR', AccountType::Asset, $otherOrg);
        $otherExpense = $this->createAccount('6600', 'Ads', AccountType::Expense, $otherOrg);
        $foreign = app(LedgerService::class)->postEntry($otherOrg->id, new JournalEntryData(
            date: '2026-03-18',
            reference: 'COMP-INV-2026-001',
            description: 'Fanfare Cécilia',
            lines: [
                new JournalLineData(accountId: (string) $otherExpense->id, debit: '600.00', credit: '0'),
                new JournalLineData(accountId: (string) $otherReceivable->id, debit: '0', credit: '600.00'),
            ],
        ));
        app(CurrentOrganization::class)->set($this->org);

        $this->assertSame([], app(InvoiceCompensationService::class)->candidates($invoice));

        foreach ([$this->receivableLine($reversed), $foreign->lines->firstWhere('credit', '600.00'), $debitOnly->lines->firstWhere('account_id', $this->receivable->id)] as $line) {
            try {
                $this->recordOffset($invoice, '300.00', transactionLineId: $line->id);
                $this->fail('Expected incompatible ledger line to be rejected.');
            } catch (InvalidPaymentException) {
                $this->assertSame('600.00', $invoice->fresh()->amountDue());
            }
        }
    }

    public function test_creating_an_offset_entry_posts_a_balanced_entry_without_bank_movement(): void
    {
        $invoice = $this->createSentInvoice();
        $entriesBefore = JournalEntry::count();

        $this->actAsOrg()->post(route('invoices.payment', $invoice), [
            'amount' => '600.00',
            'payment_date' => '2026-03-22',
            'payment_method' => 'compensation',
            'compensation_mode' => 'create',
            'counter_account_id' => $this->advertising->id,
            'description' => 'Compensation pour une insertion publicitaire',
            'reference' => 'JUST-2026-14',
            'bank_account_code' => '1020',
        ])->assertRedirect(route('invoices.show', $invoice))->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame($entriesBefore + 1, JournalEntry::count());

        $payment = $invoice->payments()->sole();
        $entry = $payment->journalEntry()->with('lines')->first();
        $this->assertSame('JUST-2026-14', $entry->reference);
        $this->assertSame('2026-03-22', $entry->date->toDateString());
        $this->assertSame('Compensation pour une insertion publicitaire', $entry->description);
        $this->assertSame(InvoiceCompensationService::OFFSET_ENTRY_TYPE, $entry->type);
        $this->assertTrue($entry->is_posted);
        $this->assertSame('600.00', $entry->lines->firstWhere('account_id', $this->advertising->id)->debit);
        $this->assertSame('600.00', $entry->lines->firstWhere('account_id', $this->receivable->id)->credit);
        $this->assertSame($entry->lines->firstWhere('account_id', $this->receivable->id)->id, $payment->matched_transaction_line_id);
        $this->assertSame(0, TransactionLine::where('account_id', $this->bank->id)->count());
    }

    public function test_created_offset_rejects_a_duplicate_reference_and_the_receivable_account(): void
    {
        $invoice = $this->createSentInvoice();
        $this->postExistingOffset('JUST-2026-14', '10.00', description: 'Unrelated');

        try {
            $this->recordOffset($invoice, '600.00', counterAccountId: $this->advertising->id, reference: 'JUST-2026-14');
            $this->fail('Expected duplicate reference to be rejected.');
        } catch (InvalidPaymentException $exception) {
            $this->assertStringContainsString('JUST-2026-14', $exception->getMessage());
        }

        try {
            $this->recordOffset($invoice, '600.00', counterAccountId: $this->receivable->id);
            $this->fail('Expected the receivable account to be rejected as counter account.');
        } catch (InvalidPaymentException) {
            $this->assertSame(0, $invoice->payments()->count());
        }
    }

    public function test_created_offset_is_refused_in_a_closed_fiscal_year(): void
    {
        $invoice = $this->createSentInvoice();
        FiscalYear::create([
            'organization_id' => $this->org->id,
            'name' => '2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'status' => FiscalYearStatus::Closed,
        ]);

        $this->expectException(InvalidPaymentException::class);

        $this->recordOffset($invoice, '600.00', counterAccountId: $this->advertising->id, paymentDate: '2025-12-31');
    }

    public function test_auto_generated_reference_is_unique(): void
    {
        $invoice = $this->createSentInvoice();
        $this->postExistingOffset('COMP-INV-2026-001', '10.00', description: 'Unrelated');

        $payment = $this->recordOffset($invoice, '100.00', counterAccountId: $this->advertising->id);

        $this->assertSame('COMP-INV-2026-001-1', $payment->journalEntry->reference);
    }

    public function test_cancelling_a_matched_offset_reopens_the_invoice_without_new_entry(): void
    {
        $invoice = $this->createSentInvoice(dueDate: now()->addMonth()->toDateString());
        $line = $this->receivableLine($this->postExistingOffset('COMP-INV-2026-001', '600.00'));
        $payment = $this->recordOffset($invoice, '600.00', transactionLineId: $line->id);
        $this->assertNotNull($line->fresh()->lettrage_key);
        $entriesBefore = JournalEntry::count();

        $this->actAsOrg()->post(route('invoices.payments.cancel-compensation', [$invoice, $payment]))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Sent, $invoice->status);
        $this->assertSame('600.00', $invoice->amountDue());
        $this->assertSame($entriesBefore, JournalEntry::count());
        $this->assertNotNull($payment->fresh()->cancelled_at);
        $this->assertNull($payment->fresh()->cancellation_journal_entry_id);
        $this->assertNull($line->fresh()->lettrage_key);
        $this->assertTrue(LettrageLot::sole()->is_reversed);

        $candidates = app(InvoiceCompensationService::class)->candidates($invoice);
        $this->assertSame('600.00', $candidates[0]['available_amount']);

        $this->recordOffset($invoice, '600.00', transactionLineId: $line->id);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_cancelling_a_created_offset_posts_a_reversal(): void
    {
        $invoice = $this->createSentInvoice(dueDate: '2026-01-31');
        $payment = $this->recordOffset($invoice, '600.00', counterAccountId: $this->advertising->id);
        $original = $payment->journalEntry;

        app(InvoiceCompensationService::class)->cancel($invoice, $payment);

        $payment->refresh();
        $reversal = $payment->cancellationJournalEntry()->with('lines')->first();
        $this->assertNotNull($reversal);
        $this->assertTrue($reversal->is_posted);
        $this->assertSame('REV-'.$original->reference, $reversal->reference);
        $this->assertSame('600.00', $reversal->lines->firstWhere('account_id', $this->receivable->id)->debit);
        $this->assertTrue(JournalEntry::whereKey($original->id)->exists());

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Overdue, $invoice->status);
        $this->assertSame('600.00', $invoice->amountDue());
        $this->assertSame([], app(InvoiceCompensationService::class)->candidates($invoice));
    }

    public function test_cancellation_is_limited_to_active_offsets_of_the_invoice(): void
    {
        $invoice = $this->createSentInvoice();
        $other = $this->createSentInvoice(number: 'INV-2026-002');
        $bankPayment = app(RecordPaymentAction::class)->execute($invoice, new RecordPaymentData('100.00', '2026-03-20', PaymentMethod::Bank, null));
        $offset = $this->recordOffset($invoice, '100.00', counterAccountId: $this->advertising->id);
        $service = app(InvoiceCompensationService::class);

        foreach ([[$invoice, $bankPayment], [$other, $offset]] as [$target, $payment]) {
            try {
                $service->cancel($target, $payment);
                $this->fail('Expected cancellation to be rejected.');
            } catch (InvalidPaymentException) {
                $this->assertNull($payment->fresh()->cancelled_at);
            }
        }

        $service->cancel($invoice, $offset);

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('already cancelled');

        $service->cancel($invoice, $offset->fresh());
    }

    public function test_offsets_cannot_be_redated(): void
    {
        $invoice = $this->createSentInvoice();
        $payment = $this->recordOffset($invoice, '100.00', counterAccountId: $this->advertising->id);

        $this->expectException(\DomainException::class);

        app(UpdatePaymentDateAction::class)->execute($invoice, $payment, '2026-03-30');
    }

    public function test_foreign_currency_invoices_do_not_support_offsets(): void
    {
        $invoice = $this->createSentInvoice(currency: 'EUR', finalize: false);

        $this->assertFalse(app(InvoiceCompensationService::class)->supportsCompensation($invoice));

        $this->actAsOrg()->get(route('invoices.show', $invoice))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('supportsCompensation', false));
    }

    public function test_compensation_requires_its_mode_specific_fields(): void
    {
        $invoice = $this->createSentInvoice();

        $this->actAsOrg()->post(route('invoices.payment', $invoice), [
            'amount' => '600.00',
            'payment_date' => '2026-03-20',
            'payment_method' => 'compensation',
            'compensation_mode' => 'create',
        ])->assertSessionHasErrors('counter_account_id');

        $this->actAsOrg()->post(route('invoices.payment', $invoice), [
            'amount' => '600.00',
            'payment_date' => '2026-03-20',
            'payment_method' => 'compensation',
            'compensation_mode' => 'match',
        ])->assertSessionHasErrors('transaction_line_id');

        $this->assertSame(0, InvoicePayment::count());
    }

    private function createAccount(string $code, string $name, AccountType $type, ?Organization $organization = null): Account
    {
        return Account::create([
            'organization_id' => ($organization ?? $this->org)->id,
            'code' => $code,
            'name' => $name,
            'type' => $type->value,
        ]);
    }

    private function createSentInvoice(
        string $number = 'INV-2026-001',
        string $amount = '600.00',
        string $currency = 'CHF',
        ?string $dueDate = null,
        bool $finalize = true,
    ): Invoice {
        $invoice = app(CreateInvoiceAction::class)->execute(new CreateInvoiceData(
            organizationId: $this->org->id,
            customerId: $this->customer->id,
            number: $number,
            issueDate: '2026-03-16',
            dueDate: $dueDate ?? '2026-04-15',
            currency: $currency,
            notes: null,
            paymentTerms: null,
            lines: [InvoiceLineData::fromArray([
                'description' => 'Concert',
                'quantity' => 1,
                'unit_price' => $amount,
                'vat_rate_id' => null,
            ])],
            taxTreatment: InvoiceTaxTreatment::Standard,
        ));

        return $finalize ? app(FinalizeInvoiceAction::class)->execute($invoice)->fresh() : $invoice;
    }

    private function postExistingOffset(string $reference, string $amount, string $description = 'Compensation pour une insertion publicitaire — Fanfare Cécilia'): JournalEntry
    {
        return $this->postEntry($reference, $amount, $this->advertising, $this->receivable, $description);
    }

    private function postEntry(string $reference, string $amount, Account $debitAccount, Account $creditAccount, string $description = 'Fanfare Cécilia'): JournalEntry
    {
        return app(LedgerService::class)->postEntry($this->org->id, new JournalEntryData(
            date: '2026-03-18',
            reference: $reference,
            description: $description,
            lines: [
                new JournalLineData(accountId: (string) $debitAccount->id, debit: $amount, credit: '0'),
                new JournalLineData(accountId: (string) $creditAccount->id, debit: '0', credit: $amount),
            ],
        ));
    }

    private function receivableLine(JournalEntry $entry): TransactionLine
    {
        return $entry->lines()->where('account_id', $this->receivable->id)->sole();
    }

    private function recordOffset(
        Invoice $invoice,
        string $amount,
        ?int $transactionLineId = null,
        ?int $counterAccountId = null,
        ?string $reference = null,
        string $paymentDate = '2026-03-20',
    ): InvoicePayment {
        $this->actingAs($this->user);

        return app(RecordPaymentAction::class)->execute($invoice->fresh(), new RecordPaymentData(
            amount: $amount,
            paymentDate: $paymentDate,
            paymentMethod: PaymentMethod::Compensation,
            reference: $reference,
            compensationMode: $transactionLineId !== null ? RecordPaymentData::COMPENSATION_MATCH : RecordPaymentData::COMPENSATION_CREATE,
            transactionLineId: $transactionLineId,
            counterAccountId: $counterAccountId,
        ));
    }
}
