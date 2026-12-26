<?php

namespace Tests\Feature\Banking;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Banking\Actions\UnreconcileTransactionAction;
use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Exceptions\NotReconciledException;
use App\Domains\Banking\Exceptions\ReconciliationFailedException;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Banking\Services\BankingService;
use App\Domains\Banking\Services\ReconciliationService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Expenses\Actions\PostExpenseAction;
use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Exceptions\ExpenseLedgerPostingException;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class UnreconcileTransactionTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        Account::create(['organization_id' => $this->organization->id, 'code' => '1020', 'name' => 'Bank', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '1100', 'name' => 'Accounts Receivable', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '3000', 'name' => 'Revenue', 'type' => AccountType::Revenue->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '6530', 'name' => 'Software', 'type' => AccountType::Expense->value]);

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->organization->id,
            'account_id' => Account::where('code', '1020')->first()->id,
            'name' => 'Main Account',
            'iban' => 'CH93 0076 2011 6238 5295 7',
            'currency' => 'CHF',
            'balance' => 10000.00,
        ]);
    }

    public function test_it_unreconciles_an_invoice_payment(): void
    {
        $client = Contact::create(['organization_id' => $this->organization->id, 'name' => 'Acme AG']);
        $invoice = Invoice::create([
            'organization_id' => $this->organization->id,
            'customer_id' => $client->id,
            'number' => 'INV-2026-001',
            'status' => InvoiceStatus::Sent,
            'issue_date' => '2026-03-01',
            'due_date' => null,
            'subtotal' => 5000.00,
            'vat_amount' => 0,
            'total' => 5000.00,
            'currency' => 'CHF',
        ]);

        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-10',
            'description' => 'Payment from Acme AG',
            'amount' => 5000.00,
            'type' => BankTransactionType::Credit,
            'reference' => 'INV-2026-001',
        ]);

        $reconciled = app(ReconciliationService::class)->reconcileWithInvoice($transaction, $invoice);
        $this->assertEquals(InvoiceStatus::Paid, $invoice->fresh()->status);
        $originalRef = $reconciled->journalEntry->reference;

        $result = app(UnreconcileTransactionAction::class)->execute($reconciled);

        $this->assertFalse($result->is_reconciled);
        $this->assertNull($result->journal_entry_id);
        $this->assertNull($result->matched_invoice_id);
        $this->assertEquals('10000.00', $result->bankAccount->balance);
        $this->assertEquals(InvoiceStatus::Sent, $invoice->fresh()->status);
        $this->assertEquals(0, $invoice->fresh()->payments()->count());

        $reversal = JournalEntry::where('organization_id', $this->organization->id)
            ->where('reference', 'REV-'.$originalRef)
            ->first();
        $this->assertNotNull($reversal);
        $this->assertTrue($reversal->is_posted);
    }

    public function test_it_reverts_an_overdue_invoice_to_overdue_not_sent(): void
    {
        $client = Contact::create(['organization_id' => $this->organization->id, 'name' => 'Acme AG']);
        $invoice = Invoice::create([
            'organization_id' => $this->organization->id,
            'customer_id' => $client->id,
            'number' => 'INV-2026-002',
            'status' => InvoiceStatus::Sent,
            'issue_date' => '2026-03-01',
            'due_date' => now()->subMonth()->toDateString(),
            'subtotal' => 5000.00,
            'vat_amount' => 0,
            'total' => 5000.00,
            'currency' => 'CHF',
        ]);

        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-10',
            'description' => 'Payment from Acme AG',
            'amount' => 5000.00,
            'type' => BankTransactionType::Credit,
            'reference' => 'INV-2026-002',
        ]);

        $reconciled = app(ReconciliationService::class)->reconcileWithInvoice($transaction, $invoice);
        app(UnreconcileTransactionAction::class)->execute($reconciled);

        $this->assertEquals(InvoiceStatus::Overdue, $invoice->fresh()->status);
    }

    private function approvedExpense(): Expense
    {
        return Expense::factory()->create([
            'organization_id' => $this->organization->id,
            'vendor' => 'Example Software',
            'expense_account_code' => '6530',
            'amount' => '100.00',
            'date' => '2026-03-11',
            'status' => ExpenseStatus::Approved,
        ]);
    }

    private function postedExpense(): Expense
    {
        return app(PostExpenseAction::class)->execute($this->approvedExpense(), '6530', '1020');
    }

    private function softwareDebit(string $amount = '100.00'): BankTransaction
    {
        return BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-12',
            'creditor_name' => 'Example Software',
            'amount' => $amount,
            'type' => BankTransactionType::Debit,
        ]);
    }

    public function test_manual_match_and_unmatch_preserve_the_original_expense_posting(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();

        $this->actAsOrg()->post(route('reconciliation.expense', $transaction), [
            'expense_id' => $expense->id,
            'expense_account_code' => '6530',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $transaction->refresh();
        $this->assertTrue($transaction->is_reconciled);
        $this->assertSame($expense->id, $transaction->matched_expense_id);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertNull($transaction->journal_entry_id);
        $this->assertSame('10000.00', $this->bankAccount->fresh()->balance);

        $result = app(UnreconcileTransactionAction::class)->execute($transaction);
        $this->assertFalse($result->is_reconciled);
        $this->assertNull($result->matched_expense_id);
        $this->assertSame(ExpenseStatus::Posted, $expense->fresh()->status);
        $this->assertSame($expense->journal_entry_id, $expense->fresh()->journal_entry_id);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame('10000.00', $this->bankAccount->fresh()->balance);
    }

    public function test_auto_match_links_the_existing_posting_only_once(): void
    {
        config(['features.auto_reconciliation' => true]);
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();
        $service = app(ReconciliationService::class);

        $this->assertSame(1, $service->autoReconcile($this->bankAccount)['matched']);
        $this->assertSame(0, $service->autoReconcile($this->bankAccount)['matched']);
        $this->assertSame($expense->id, $transaction->fresh()->matched_expense_id);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame($expense->journal_entry_id, $expense->fresh()->journal_entry_id);

        $this->expectException(ReconciliationFailedException::class);
        $service->reconcileWithExpense($this->softwareDebit(), $expense, '6530');
    }

    public function test_a_mismatched_debit_cannot_be_linked_to_a_posted_expense(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit('99.00');

        try {
            app(ReconciliationService::class)->reconcileWithExpense($transaction, $expense, '6530');
            $this->fail('A different bank amount cannot settle this posting.');
        } catch (ReconciliationFailedException) {
            $this->assertFalse($transaction->fresh()->is_reconciled);
            $this->assertDatabaseCount('journal_entries', 1);
        }
    }

    public function test_another_bank_cannot_claim_the_same_amount(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();
        $other = Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1030', 'name' => 'Other bank', 'type' => AccountType::Asset->value,
        ]);
        $this->bankAccount->update(['account_id' => $other->id]);

        $this->expectException(ReconciliationFailedException::class);
        app(ReconciliationService::class)->reconcileWithExpense($transaction, $expense, '6530');
    }

    public function test_an_existing_bank_posting_is_not_owned_by_a_new_match(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();
        $transaction->update(['journal_entry_id' => $expense->journal_entry_id]);

        $this->expectException(ReconciliationFailedException::class);
        app(ReconciliationService::class)->reconcileWithExpense($transaction, $expense, '6530');
    }

    public function test_a_renamed_reversal_only_invalidates_a_match_once_posted(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();
        $ledger = app(LedgerService::class);
        $draft = $ledger->reverseEntry($expense->journalEntry);
        $draft->update(['reference' => 'Adjusted cancellation']);
        $service = app(ReconciliationService::class);

        $matched = $service->reconcileWithExpense($transaction, $expense, '6530');
        $this->assertTrue($matched->is_reconciled);
        app(UnreconcileTransactionAction::class)->execute($matched);
        $ledger->postDraft($draft);
        $this->assertSame('0.00', $this->bankAccount->derivedBalance());

        $this->expectException(ReconciliationFailedException::class);
        try {
            $service->reconcileWithExpense($transaction, $expense, '6530');
        } finally {
            $this->assertFalse($transaction->refresh()->is_reconciled);
            $this->assertNull($transaction->matched_expense_id);
            $this->assertDatabaseCount('journal_entries', 2);
        }
    }

    public function test_a_stale_direct_post_cannot_duplicate_an_expense_posted_by_reconciliation(): void
    {
        $stale = $this->approvedExpense();
        $matched = app(ReconciliationService::class)
            ->reconcileWithExpense($this->softwareDebit(), $stale->fresh(), '6530');

        $this->expectException(ExpenseLedgerPostingException::class);
        try {
            app(PostExpenseAction::class)->execute($stale, '6530', '1020');
        } finally {
            $this->assertSame('-100.00', $this->bankAccount->derivedBalance());
            $this->assertSame($matched->journal_entry_id, $stale->fresh()->journal_entry_id);
            $this->assertDatabaseCount('journal_entries', 1);
        }
    }

    public function test_a_bank_posting_cannot_be_overwritten_by_an_unposted_expense(): void
    {
        $transaction = $this->softwareDebit();
        $bankPosting = app(BankingService::class)
            ->postBankTransaction($transaction, '6530');
        $expense = $this->approvedExpense();

        $this->expectException(ReconciliationFailedException::class);
        try {
            app(ReconciliationService::class)->reconcileWithExpense($bankPosting, $expense, '6530');
        } finally {
            $this->assertSame($bankPosting->journal_entry_id, $transaction->fresh()->journal_entry_id);
            $this->assertNull($expense->fresh()->journal_entry_id);
            $this->assertDatabaseCount('journal_entries', 1);
        }
    }

    public function test_an_unposted_expense_cannot_be_matched_to_a_different_debit(): void
    {
        $transaction = $this->softwareDebit('99.00');
        $expense = $this->approvedExpense();
        $this->expectException(ReconciliationFailedException::class);
        try {
            app(ReconciliationService::class)->reconcileWithExpense($transaction, $expense, '6530');
        } finally {
            $this->assertFalse($transaction->refresh()->is_reconciled);
            $this->assertNull($expense->fresh()->journal_entry_id);
            $this->assertSame('10000.00', $this->bankAccount->fresh()->balance);
            $this->assertDatabaseCount('journal_entries', 0);
        }
    }

    public function test_auto_match_uses_the_gross_amount_of_a_posted_vat_expense(): void
    {
        config(['features.auto_reconciliation' => true]);
        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1170', 'name' => 'Input VAT', 'type' => AccountType::Asset->value,
        ]);
        $rate = VatRate::create([
            'organization_id' => $this->organization->id,
            'name' => 'Standard', 'rate' => 8.10, 'code' => 'NORMAL', 'is_default' => true,
        ]);
        $expense = $this->approvedExpense();
        $expense->update(['vat_rate_id' => $rate->id, 'vat_amount' => '8.10']);
        $expense = app(PostExpenseAction::class)->execute($expense, '6530', '1020');
        $transaction = $this->softwareDebit('108.10');
        $this->assertSame('-108.10', $this->bankAccount->derivedBalance());
        $this->actAsOrg()->get(route('reconciliation.show', $this->bankAccount))
            ->assertInertia(fn ($page) => $page
                ->where('openExpenses.0.gross_amount', '108.10')
                ->where("suggestions.{$transaction->id}.expenses.0.gross_amount", '108.10'));

        $this->assertSame(1, app(ReconciliationService::class)->autoReconcile($this->bankAccount)['matched']);
        $this->assertSame($expense->id, $transaction->fresh()->matched_expense_id);
        $this->assertSame('-108.10', $this->bankAccount->derivedBalance());
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('vat_entries', 1);
    }

    public function test_reconciliation_rechecks_the_currency_and_owner_of_a_posted_expense(): void
    {
        $expense = $this->postedExpense();
        $transaction = $this->softwareDebit();
        $this->bankAccount->update(['currency' => 'EUR']);
        $this->actAsOrg()->post(route('reconciliation.expense', $transaction), [
            'expense_id' => $expense->id, 'expense_account_code' => '6530',
        ])->assertSessionHas('error', __('app.reconciliation_currency_mismatch'));

        $this->bankAccount->update(['currency' => 'CHF']);
        $foreign = Expense::factory()->create(['amount' => '100.00']);
        $this->post(route('reconciliation.expense', $transaction), [
            'expense_id' => $foreign->id, 'expense_account_code' => '6530',
        ])->assertSessionHasErrors('expense_id');
        $this->assertFalse($transaction->refresh()->is_reconciled);
        $this->assertNull($transaction->matched_expense_id);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_it_unreconciles_an_expense_payment(): void
    {
        $expense = Expense::create([
            'organization_id' => $this->organization->id,
            'category' => 'Software',
            'description' => 'GitHub Pro',
            'amount' => 200.00,
            'vat_amount' => 0,
            'date' => '2026-03-12',
            'vendor' => 'GitHub',
            'status' => ExpenseStatus::Approved,
            'currency' => 'CHF',
        ]);

        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-12',
            'description' => 'GitHub Pro subscription',
            'amount' => 200.00,
            'type' => BankTransactionType::Debit,
            'reference' => 'EXP-GITHUB',
        ]);

        $reconciled = app(ReconciliationService::class)->reconcileWithExpense($transaction, $expense, '6530');
        $this->assertEquals(ExpenseStatus::Posted, $expense->fresh()->status);

        $result = app(UnreconcileTransactionAction::class)->execute($reconciled);

        $this->assertFalse($result->is_reconciled);
        $this->assertNull($result->matched_expense_id);
        $this->assertEquals('10000.00', $result->bankAccount->balance);
        $this->assertEquals(ExpenseStatus::Approved, $expense->fresh()->status);
        $this->assertNull($expense->fresh()->journal_entry_id);
    }

    public function test_it_unreconciles_a_manual_contra_account_match(): void
    {
        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-14',
            'description' => 'Misc income',
            'amount' => 1500.00,
            'type' => BankTransactionType::Credit,
            'reference' => 'MISC-001',
        ]);

        $reconciled = app(ReconciliationService::class)->reconcileWithContraAccount($transaction, '3000');
        $this->assertEquals('11500.00', $reconciled->bankAccount->fresh()->balance);

        $result = app(UnreconcileTransactionAction::class)->execute($reconciled);

        $this->assertFalse($result->is_reconciled);
        $this->assertNull($result->journal_entry_id);
        $this->assertEquals('10000.00', $result->bankAccount->balance);
    }

    public function test_it_refuses_to_unreconcile_a_transaction_that_is_not_reconciled(): void
    {
        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-14',
            'description' => 'Unreconciled',
            'amount' => 100.00,
            'type' => BankTransactionType::Credit,
        ]);

        $this->expectException(NotReconciledException::class);
        app(UnreconcileTransactionAction::class)->execute($transaction);
    }

    public function test_unreconcile_route_reverts_the_transaction(): void
    {
        $transaction = BankTransaction::create([
            'bank_account_id' => $this->bankAccount->id,
            'date' => '2026-03-14',
            'description' => 'Misc income',
            'amount' => 1500.00,
            'type' => BankTransactionType::Credit,
            'reference' => 'MISC-002',
        ]);
        app(ReconciliationService::class)->reconcileWithContraAccount($transaction, '3000');

        $response = $this->actAsOrg()->post("/reconciliation/transactions/{$transaction->id}/unreconcile");

        $response->assertRedirect();
        $this->assertFalse($transaction->fresh()->is_reconciled);
    }
}
