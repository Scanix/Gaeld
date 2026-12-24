<?php

namespace App\Domains\Banking\Services;

use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Exceptions\AlreadyReconciledException;
use App\Domains\Banking\Exceptions\ReconciliationFailedException;
use App\Domains\Banking\Exceptions\UnlinkedBankAccountException;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Expenses\DTOs\RecordExpensePaymentData;
use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Expenses\Services\ExpenseService;
use App\Support\Money;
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
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $bankAccount = $transaction->bankAccount;
            $orgId = $bankAccount->organization_id;

            $this->validatePreconditions($transaction, $bankAccount);
            $expense = Expense::query()->where('organization_id', $orgId)->lockForUpdate()->findOrFail($expense->id);
            $this->validateDocumentCurrency($bankAccount, $expense->currency);

            $amount = Money::absoluteAmount((string) $transaction->amount);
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

        if ($expense->status !== ExpenseStatus::Posted
            || $transaction->journal_entry_id !== null
            || $transaction->type !== BankTransactionType::Debit
            || ! $entry
            || Money::compare($amount, '0') <= 0
            || ! $entry->lines()
                ->where('account_id', $transaction->bankAccount->account_id)
                ->where('credit', $amount)
                ->exists()
            || $this->ledgerQuery->isDuplicateReference($expense->organization_id, 'REV-'.$entry->reference)
            || BankTransaction::where('matched_expense_id', $expense->id)->exists()) {
            throw new ReconciliationFailedException(__('app.reconciliation_expense_mismatch'));
        }

        // Only entries created by reconciliation belong to the transaction.
        // Unmatching a link must leave the original expense and its bank posting intact.
        $transaction->update([
            'matched_expense_id' => $expense->id,
            'is_reconciled' => true,
        ]);

        return $transaction->fresh(['journalEntry.lines', 'matchedExpense', 'bankAccount']);
    }
}
