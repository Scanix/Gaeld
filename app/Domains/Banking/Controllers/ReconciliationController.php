<?php

namespace App\Domains\Banking\Controllers;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\DTOs\JournalEntryAttachmentData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\JournalEntryAttachment;
use App\Domains\Accounting\Queries\AccountQuery;
use App\Domains\Banking\Actions\UnreconcileTransactionAction;
use App\Domains\Banking\Exceptions\AlreadyReconciledException;
use App\Domains\Banking\Exceptions\NotReconciledException;
use App\Domains\Banking\Exceptions\ReconciliationFailedException;
use App\Domains\Banking\Exceptions\UnlinkedBankAccountException;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Banking\Models\BankMatch;
use App\Domains\Banking\Models\BankTransaction;
use App\Domains\Banking\Requests\ImportCamtRequest;
use App\Domains\Banking\Requests\ReconcileExpenseRequest;
use App\Domains\Banking\Requests\ReconcileInvoiceRequest;
use App\Domains\Banking\Requests\ReconcileManualRequest;
use App\Domains\Banking\Services\BankImportService;
use App\Domains\Banking\Services\PersonalPatternService;
use App\Domains\Banking\Services\ReconciliationService;
use App\Domains\Banking\Services\SuggestionService;
use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Http\Controllers\Concerns\HandlesFlashErrorResponses;
use App\Http\Controllers\Controller;
use App\Support\Exceptions\FeatureDisabledException;
use App\Support\FeatureFlag;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bank reconciliation: matching transactions to invoices/expenses
 * and confirming or rejecting suggested matches.
 */
class ReconciliationController extends Controller
{
    use HandlesFlashErrorResponses;

    public function __construct(
        private BankImportService $importService,
        private ReconciliationService $reconciliationService,
        private SuggestionService $suggestionService,
        private PersonalPatternService $personalPatternService,
    ) {}

    /**
     * Reconciliation dashboard — list bank accounts and unreconciled transactions.
     */
    public function index(): Response
    {
        $this->authorize('viewAny', BankAccount::class);

        $bankAccounts = BankAccount::with('ledgerAccount')
            ->withCount([
                'transactions as unreconciled_count' => fn ($q) => $q->where('is_reconciled', false),
            ])
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        // Decorate each item with the GL-derived balance so the listing
        // matches what the bank-detail and Banking listing already show.
        foreach ($bankAccounts->items() as $ba) {
            $ba->setAttribute('derived_balance', $ba->derivedBalance());
        }

        return Inertia::render('Banking/Reconciliation', [
            'bankAccounts' => $bankAccounts,
        ]);
    }

    /**
     * Show transactions for a bank account with reconciliation UI.
     */
    public function show(BankAccount $bankAccount, Request $request): Response
    {
        $this->authorize('view', $bankAccount);

        $filter = $request->input('filter', 'unreconciled');

        $transactionsQuery = $bankAccount->transactions()
            ->with(['bankAccount', 'matchedInvoice.customer', 'matchedExpense', 'journalEntry'])
            ->orderByDesc('date');

        if ($filter === 'unreconciled') {
            $transactionsQuery->where('is_reconciled', false);
        } elseif ($filter === 'reconciled') {
            $transactionsQuery->where('is_reconciled', true);
        }

        $transactions = $transactionsQuery
            ->paginate(config('accounting.pagination.reconciliation'))
            ->withQueryString();

        $this->shareJournalAttachments($transactions);

        // Only generate suggestions for unreconciled transactions on the current page
        // to avoid N+1 query storms across already-reconciled items
        $unreconciledOnPage = collect($transactions->items())
            ->filter(fn (BankTransaction $t) => ! $t->is_reconciled);

        $suggestions = $unreconciledOnPage->isNotEmpty()
            ? $this->suggestionService->generateSuggestionsForTransactions($unreconciledOnPage)
            : (object) [];

        // For mixed-use accounts, check which unreconciled transactions
        // match known personal counterparty patterns
        $personalSuggestions = [];
        if ($bankAccount->is_mixed_use && $unreconciledOnPage->isNotEmpty()) {
            $personalSuggestions = $unreconciledOnPage
                ->filter(fn (BankTransaction $tx) => $this->personalPatternService->isLikelyPersonal($tx, $bankAccount->organization_id))
                ->pluck('id')
                ->values()
                ->all();
        }

        // Fetch invoices for the searchable reconciliation selector.
        // Include paid invoices so users can link a bank transaction to an
        // invoice that was already recorded as paid through another channel.
        $documentCurrency = $bankAccount->documentReconciliationCurrency();
        $openInvoices = Invoice::query()
            ->whereRaw('UPPER(currency) = ?', [$documentCurrency])
            ->whereIn('status', [
                InvoiceStatus::Sent->value,
                InvoiceStatus::Overdue->value,
                InvoiceStatus::Paid->value,
            ])
            ->with('customer:id,name')
            ->orderByDesc('issue_date')
            ->get(['id', 'number', 'total', 'currency', 'customer_id', 'issue_date', 'status']);

        // Fetch posted, not-yet-reconciled expenses for the searchable expense selector.
        $reconciledExpenseIds = BankTransaction::query()
            ->whereHas('bankAccount')
            ->whereNotNull('matched_expense_id')
            ->pluck('matched_expense_id');

        $openExpenses = Expense::query()
            ->whereRaw('UPPER(currency) = ?', [$documentCurrency])
            ->where('status', ExpenseStatus::Posted)
            ->whereNotIn('id', $reconciledExpenseIds)
            ->orderByDesc('date')
            ->get(['id', 'description', 'vendor', 'category', 'amount', 'currency', 'date', 'status', 'expense_account_code']);

        $bankAccount->load('ledgerAccount');
        $bankAccount->setAttribute('derived_balance', $bankAccount->derivedBalance());

        return Inertia::render('Banking/ReconciliationShow', [
            'bankAccount' => $bankAccount,
            'transactions' => $transactions,
            'suggestions' => $suggestions,
            'personalSuggestions' => $personalSuggestions,
            'filter' => $filter,
            'openInvoices' => $openInvoices,
            'openExpenses' => $openExpenses,
            'expenseAccounts' => AccountQuery::forSelect(AccountType::Expense),
            'vatSettlements' => $this->availableVatSettlements($bankAccount->organization_id),
            'pageFeatures' => [
                'auto_reconciliation' => FeatureFlag::enabled('auto_reconciliation'),
            ],
        ]);
    }

    /** @param LengthAwarePaginator<int, BankTransaction> $transactions */
    private function shareJournalAttachments(LengthAwarePaginator $transactions): void
    {
        $entries = $transactions->getCollection()
            ->map(fn (BankTransaction $transaction) => $transaction->journalEntry)
            ->filter(fn (?JournalEntry $entry) => $entry !== null && Gate::allows('view', $entry))
            ->keyBy('id');

        if ($entries->isEmpty()) {
            return;
        }

        $attachmentsByEntry = JournalEntryAttachment::query()
            ->whereIn('journal_entry_id', $entries->keys())
            ->with('user:id,name')
            ->oldest()
            ->orderBy('id')
            ->get()
            ->groupBy('journal_entry_id');

        foreach ($transactions->items() as $transaction) {
            $entry = $transaction->journalEntry;

            if ($entry !== null && $entries->has($entry->id)) {
                $entry->setAttribute('attachments', JournalEntryAttachmentData::forEntry(
                    $entry,
                    $attachmentsByEntry->get($entry->id, []),
                    false,
                ));
                $entry->setAttribute('show_url', route('accounting.journal-entries.show', $entry));
            }
        }
    }

    /**
     * Upload and import a CAMT file.
     */
    public function import(ImportCamtRequest $request, BankAccount $bankAccount): RedirectResponse
    {
        $this->authorize('update', $bankAccount);

        $file = $request->file('camt_file');
        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            return $this->backWithError('Could not read the uploaded file.');
        }
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($file->getClientOriginalName()));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        try {
            if ($extension === 'csv') {
                $mapping = $request->validated('csv_mapping', []);
                $delimiter = $request->validated('csv_delimiter', ',');
                $import = $this->importService->importCsvFile($bankAccount, $content, $filename, $mapping, $delimiter);
            } elseif (in_array($extension, ['sta', 'mt940', 'mt9', 'fin', 'swi'])) {
                $import = $this->importService->importMt940File($bankAccount, $content, $filename);
            } else {
                $import = $this->importService->importCamtFile($bankAccount, $content, $filename);
            }

            return redirect()->route('reconciliation.show', $bankAccount)
                ->with('success', __('app.transactions_imported', ['count' => $import->transaction_count, 'filename' => $filename]));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->backWithError($e);
        }
    }

    /**
     * Reconcile a transaction with an invoice.
     */
    public function reconcileInvoice(ReconcileInvoiceRequest $request, BankTransaction $transaction): RedirectResponse
    {
        $bankAccount = $transaction->bankAccount;
        $this->authorize('update', $bankAccount);

        $validated = $request->validated();

        /** @var Invoice $invoice */
        $invoice = Invoice::query()->findOrFail($validated['invoice_id']);

        try {
            $this->reconciliationService->reconcileWithInvoice($transaction, $invoice);
        } catch (AlreadyReconciledException|UnlinkedBankAccountException|ReconciliationFailedException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.transaction_reconciled_invoice', ['number' => $invoice->number]));
    }

    /**
     * Reconcile a transaction with an expense.
     */
    public function reconcileExpense(ReconcileExpenseRequest $request, BankTransaction $transaction): RedirectResponse
    {
        $bankAccount = $transaction->bankAccount;
        $this->authorize('update', $bankAccount);

        $validated = $request->validated();

        /** @var Expense $expense */
        $expense = Expense::query()->findOrFail($validated['expense_id']);

        try {
            $this->reconciliationService->reconcileWithExpense(
                $transaction,
                $expense,
                $validated['expense_account_code'],
            );
        } catch (AlreadyReconciledException|UnlinkedBankAccountException|ReconciliationFailedException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.transaction_reconciled_expense'));
    }

    /**
     * Manually reconcile a transaction with a contra account.
     */
    public function reconcileManual(ReconcileManualRequest $request, BankTransaction $transaction): RedirectResponse
    {
        $bankAccount = $transaction->bankAccount;
        $this->authorize('update', $bankAccount);

        $validated = $request->validated();

        try {
            $this->reconciliationService->reconcileWithContraAccount(
                $transaction,
                $validated['contra_account_code'],
            );
        } catch (AlreadyReconciledException|UnlinkedBankAccountException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.transaction_reconciled'));
    }

    public function reconcileVat(Request $request, BankTransaction $transaction, CurrentOrganization $currentOrg): RedirectResponse
    {
        $transaction->loadMissing('bankAccount');
        $bankAccount = $transaction->getRelation('bankAccount');
        if (! $bankAccount instanceof BankAccount || $bankAccount->organization_id !== $currentOrg->id()) {
            abort(404);
        }

        $this->authorize('update', $bankAccount);
        $validated = $request->validate([
            'vat_settlement_id' => ['required', 'uuid'],
        ]);
        $settlement = JournalEntry::query()
            ->where('organization_id', $currentOrg->id())
            ->whereKey($validated['vat_settlement_id'])
            ->firstOrFail();

        try {
            $this->reconciliationService->reconcileWithVatSettlement($transaction, $settlement);
        } catch (AlreadyReconciledException|UnlinkedBankAccountException|ReconciliationFailedException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()->with('success', __('app.vat_payment_reconciled'));
    }

    /**
     * Confirm a match: reconcile + record payment in one click.
     */
    public function confirmMatch(BankMatch $match): RedirectResponse
    {
        $bankAccount = $match->bankTransaction->bankAccount;
        $this->authorize('update', $bankAccount);

        try {
            $this->reconciliationService->confirmMatch($match);
        } catch (AlreadyReconciledException|UnlinkedBankAccountException|ReconciliationFailedException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.match_confirmed', ['number' => $match->invoice->number]));
    }

    /**
     * Undo a reconciliation: reverse the journal entry, undo the linked
     * invoice/expense side-effects, and restore the transaction to
     * unreconciled so it can be corrected.
     */
    public function unreconcile(BankTransaction $transaction, UnreconcileTransactionAction $action): RedirectResponse
    {
        $bankAccount = $transaction->bankAccount;
        $this->authorize('update', $bankAccount);

        try {
            $action->execute($transaction);
        } catch (NotReconciledException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.transaction_unreconciled'));
    }

    /**
     * Auto-reconcile all unreconciled transactions (EE only).
     */
    public function autoReconcile(BankAccount $bankAccount): RedirectResponse
    {
        $this->authorize('update', $bankAccount);

        try {
            $result = $this->reconciliationService->autoReconcile($bankAccount);
        } catch (FeatureDisabledException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.auto_reconciliation_complete', ['matched' => $result['matched'], 'unmatched' => $result['unmatched']]));
    }

    /**
     * Mark a transaction as personal (mixed-use accounts only).
     */
    public function reconcilePersonal(BankTransaction $transaction): RedirectResponse
    {
        $transaction->loadMissing('bankAccount');
        /** @var BankAccount $bankAccount */
        $bankAccount = $transaction->bankAccount;
        $this->authorize('update', $bankAccount);

        if (! $bankAccount->is_mixed_use) {
            return $this->backWithError(__('app.mixed_use_required'));
        }

        try {
            $this->reconciliationService->reconcileAsPersonal($transaction);
        } catch (AlreadyReconciledException|UnlinkedBankAccountException $e) {
            return $this->backWithError($e);
        }

        return redirect()->back()
            ->with('success', __('app.transaction_marked_personal'));
    }

    /**
     * Bulk mark transactions as personal (mixed-use accounts only).
     */
    public function bulkReconcilePersonal(Request $request, BankAccount $bankAccount): RedirectResponse
    {
        $this->authorize('update', $bankAccount);

        if (! $bankAccount->is_mixed_use) {
            return $this->backWithError(__('app.mixed_use_required'));
        }

        $validated = $request->validate([
            'transaction_ids' => 'required|array|min:1',
            'transaction_ids.*' => 'integer|exists:bank_transactions,id',
        ]);

        $transactions = BankTransaction::with('bankAccount')
            ->where('bank_account_id', $bankAccount->id)
            ->whereIn('id', $validated['transaction_ids'])
            ->where('is_reconciled', false)
            ->get();

        $result = $this->reconciliationService->bulkReconcileAsPersonal($transactions);

        return redirect()->back()
            ->with('success', __('app.transactions_marked_personal', [
                'count' => $result['reconciled'],
            ]));
    }

    /**
     * @return array<int, array{id: string, reference: string, amount: string, direction: string}>
     */
    private function availableVatSettlements(string $organizationId): array
    {
        $settlements = JournalEntry::query()
            ->where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->where('type', 'vat_settlement')
            ->with('lines.account')
            ->orderByDesc('date')
            ->get();
        $matchedIds = BankTransaction::query()
            ->whereHas('bankAccount', fn ($query) => $query->where('organization_id', $organizationId))
            ->whereNotNull('vat_settlement_journal_entry_id')
            ->pluck('vat_settlement_journal_entry_id')
            ->map(fn ($id): string => (string) $id)
            ->all();
        $reversedReferences = JournalEntry::query()
            ->where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->whereIn('reference', $settlements->map(fn ($settlement): string => 'REV-'.$settlement->reference)->all())
            ->pluck('reference')
            ->all();

        return $settlements
            ->reject(fn (JournalEntry $settlement): bool => in_array((string) $settlement->id, $matchedIds, true)
                || in_array('REV-'.$settlement->reference, $reversedReferences, true))
            ->map(function (JournalEntry $settlement): ?array {
                $line = $settlement->lines->first(
                    fn ($line): bool => $line->account?->code === AccountCode::VAT_PAYABLE_AFC,
                );

                if (! $line) {
                    return null;
                }

                if (Money::isPositive((string) $line->credit)) {
                    return [
                        'id' => (string) $settlement->id,
                        'reference' => (string) $settlement->reference,
                        'amount' => (string) $line->credit,
                        'direction' => 'debit',
                    ];
                }

                if (Money::isPositive((string) $line->debit)) {
                    return [
                        'id' => (string) $settlement->id,
                        'reference' => (string) $settlement->reference,
                        'amount' => (string) $line->debit,
                        'direction' => 'credit',
                    ];
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }
}
