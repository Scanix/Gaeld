<?php

namespace App\Domains\Banking\Services;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\JournalEvent;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Exceptions\AlreadyReconciledException;
use App\Domains\Banking\Exceptions\ReconciliationFailedException;
use App\Domains\Banking\Exceptions\UnlinkedBankAccountException;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Expenses\DTOs\RecordExpensePaymentData;
use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Enums\ExpenseType;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Expenses\Services\ExpenseService;
use App\Support\Money;
use App\Support\SwissRounding;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles bank transactions against expenses.
 */
class ExpenseReconciler
{
    use ReconciliationPreconditions;
    use ReconciliationReference;

    private const REFERENCE_PREFIX = 'REC-';

    public function __construct(
        private LedgerQueryService $ledgerQuery,
        private ExpenseService $expenseService,
        private BankingService $bankingService,
    ) {}

    /**
     * Manually reconcile a bank transaction with an expense.
     *
     * @throws AlreadyReconciledException
     * @throws ReconciliationFailedException
     * @throws UnlinkedBankAccountException
     */
    public function reconcileWithExpense(
        BankTransaction $transaction,
        Expense $expense,
        string $expenseAccountCode,
    ): BankTransaction {
        return DB::transaction(function () use ($transaction, $expense, $expenseAccountCode) {
            $transaction = BankTransaction::query()
                ->where('bank_account_id', $transaction->bank_account_id)
                ->lockForUpdate()->findOrFail($transaction->id);
            $bankAccount = $transaction->bankAccount;
            $orgId = $bankAccount->organization_id;

            $this->validatePreconditions($transaction, $bankAccount);
            $expense = Expense::query()->where('organization_id', $orgId)->lockForUpdate()->findOrFail($expense->id);
            $this->validateDocumentCurrency($bankAccount, $expense->currency);

            $amount = Money::absoluteAmount((string) $transaction->amount);
            $gross = $expense->gross_amount;
            if (strtoupper($expense->currency) === 'CHF' && strtolower((string) $expense->payment_method) === 'cash') {
                $gross = SwissRounding::roundToFiveCents(Money::of($gross));
            }

            if ($transaction->type !== BankTransactionType::Debit
                || $transaction->journal_entry_id !== null
                || $transaction->matched_invoice_id !== null
                || $transaction->matched_expense_id !== null
                || $transaction->vat_settlement_journal_entry_id !== null
                || $expense->status === ExpenseStatus::Cancelled
                || $expense->type === ExpenseType::CreditNote
                || ! Money::isPositive((string) $expense->amount)
                || ! Money::isPositive($amount)
                || Money::compare($amount, $gross) !== 0
                || BankTransaction::where('matched_expense_id', $expense->id)->exists()) {
                throw new ReconciliationFailedException(__('app.reconciliation_expense_mismatch'));
            }

            if ($expense->journal_entry_id !== null) {
                return $this->linkPostedExpense($transaction, $expense, $amount);
            }

            $netAmount = Money::absoluteAmount((string) $expense->amount);
            $reference = $this->buildReference($orgId, $transaction);

            $journalEntry = $this->expenseService->postToLedger($expense, RecordExpensePaymentData::forReconciliation(
                amount: $netAmount,
                paymentDate: $transaction->date->toDateString(),
                reference: $reference,
                transactionDescription: $transaction->description ?? $transaction->reference ?? (string) $transaction->id,
                expenseDescription: $expense->description ?? $expense->vendor ?? (string) $expense->id,
                expenseAccountCode: $expenseAccountCode,
                bankAccountCode: $bankAccount->ledgerAccount->code,
            ));

            $this->assertBankPosting($journalEntry, $transaction, $amount);
            $this->bankingService->updateBankAccountBalance($bankAccount, $amount, false);

            $transaction->update([
                'journal_entry_id' => $journalEntry->id,
                'matched_expense_id' => $expense->id,
                'is_reconciled' => true,
            ]);

            return $transaction->fresh(['journalEntry.lines', 'matchedExpense', 'bankAccount']);
        });
    }

    private function linkPostedExpense(BankTransaction $transaction, Expense $expense, string $amount): BankTransaction
    {
        $entry = $expense->journalEntry()
            ->where('organization_id', $expense->organization_id)
            ->where('is_posted', true)
            ->lockForUpdate()
            ->first();

        if ($expense->status !== ExpenseStatus::Posted || ! $entry || $this->hasPostedReversal($entry)) {
            throw new ReconciliationFailedException(__('app.reconciliation_expense_mismatch'));
        }

        $this->assertBankPosting($entry, $transaction, $amount);

        // Only entries created by reconciliation belong to the transaction.
        // Unmatching a link must leave the original expense and its bank posting intact.
        $transaction->update([
            'matched_expense_id' => $expense->id,
            'is_reconciled' => true,
        ]);

        return $transaction->fresh(['journalEntry.lines', 'matchedExpense', 'bankAccount']);
    }

    private function assertBankPosting(JournalEntry $entry, BankTransaction $transaction, string $amount): void
    {
        $bankLines = $entry->lines->where('account_id', $transaction->bankAccount->account_id);
        if ($bankLines->count() !== 1
            || Money::compare($bankLines->first()->credit, $amount) !== 0
            || Money::compare($bankLines->first()->debit, '0') !== 0) {
            throw new ReconciliationFailedException(__('app.reconciliation_expense_mismatch'));
        }
    }

    private function hasPostedReversal(JournalEntry $entry): bool
    {
        // The reference can be edited while the reversal is still a draft.
        // Lock candidates before checking their current posting state.
        $linked = JournalEvent::query()
            ->where('organization_id', $entry->organization_id)
            ->where('event_type', 'reversed')
            ->where('payload->original_entry_id', $entry->id)
            ->select('journal_entry_id');

        return JournalEntry::query()
            ->where('organization_id', $entry->organization_id)
            ->where(fn ($query) => $query->where('reference', 'REV-'.$entry->reference)->orWhereIn('id', $linked))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'is_posted'])
            ->contains('is_posted', true);
    }
}
