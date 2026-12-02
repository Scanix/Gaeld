<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\LettrageLot;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\LettrageService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Services\WebhookService;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Settles invoices by accounting offset (compensation) — no bank movement.
 *
 * An offset either matches an existing posted credit on the invoice's
 * receivable account (no new entry is posted) or creates a balanced
 * offset entry (debit counter account, credit receivable). Every offset
 * is stored as an InvoicePayment linked to the receivable credit line it
 * consumes, so a line can never be allocated beyond its credit amount.
 * Fully settled invoices are lettered through the existing LettrageService.
 */
class InvoiceCompensationService
{
    /** Journal entry type of offset entries posted by this service. */
    public const OFFSET_ENTRY_TYPE = 'invoice_compensation';

    private const EXCLUDED_ENTRY_TYPES = ['reversal', 'payment_date_correction', 'compensation_reversal'];

    public function __construct(
        private LedgerService $ledgerService,
        private LedgerQueryService $ledgerQuery,
        private LettrageService $lettrage,
        private VatPeriodLockService $vatPeriodLocks,
        private WebhookService $webhooks,
    ) {}

    /**
     * Existing ledger lines that plausibly settle the invoice, best matches first.
     *
     * @return array<int, array{transaction_line_id: int, journal_entry_id: string, reference: string|null, description: string|null, date: string, credit: string, available_amount: string, suggested_amount: string, matches_reference: bool, matches_customer: bool, matches_amount: bool}>
     */
    public function candidates(Invoice $invoice): array
    {
        if (! $this->supportsCompensation($invoice)) {
            return [];
        }

        try {
            $receivable = $this->receivableAccount($invoice);
        } catch (ModelNotFoundException) {
            return [];
        }

        $amountDue = $invoice->amountDue();
        if (! Money::isPositive($amountDue)) {
            return [];
        }

        $invoiceNumber = Str::lower((string) $invoice->number);
        $customerName = Str::lower(trim((string) ($invoice->customer_snapshot['name'] ?? $invoice->customer->name ?? '')));

        return $this->compatibleLinesQuery($invoice, $receivable)
            ->with('journalEntry:id,date,reference,description')
            ->orderByDesc('transaction_lines.id')
            ->limit(200)
            ->get()
            ->map(function (TransactionLine $line) use ($amountDue, $invoiceNumber, $customerName): ?array {
                $available = Money::subtract((string) $line->credit, (string) ($line->getAttribute('allocated_amount') ?? '0'));
                if (! Money::isPositive($available)) {
                    return null;
                }

                $entry = $line->journalEntry;
                $haystack = Str::lower(implode(' ', [$entry->reference, $entry->description, $line->description]));
                $matchesReference = $invoiceNumber !== '' && str_contains($haystack, $invoiceNumber);
                $matchesCustomer = $customerName !== '' && str_contains($haystack, $customerName);
                $matchesAmount = Money::compare($available, $amountDue) === 0;

                if (! $matchesReference && ! $matchesCustomer && ! $matchesAmount) {
                    return null;
                }

                return [
                    'transaction_line_id' => (int) $line->id,
                    'journal_entry_id' => (string) $entry->id,
                    'reference' => $entry->reference,
                    'description' => $entry->description ?? $line->description,
                    'date' => $entry->date->toDateString(),
                    'credit' => Money::round((string) $line->credit),
                    'available_amount' => Money::round($available),
                    'suggested_amount' => Money::round(Money::compare($available, $amountDue) < 0 ? $available : $amountDue),
                    'matches_reference' => $matchesReference,
                    'matches_customer' => $matchesCustomer,
                    'matches_amount' => $matchesAmount,
                ];
            })
            ->filter()
            ->sortBy([
                ['matches_reference', 'desc'],
                ['matches_customer', 'desc'],
                ['matches_amount', 'desc'],
                ['date', 'desc'],
            ])
            ->values()
            ->all();
    }

    /**
     * Record an accounting offset against the invoice.
     *
     * @throws InvalidPaymentException
     */
    public function record(Invoice $invoice, RecordPaymentData $data): InvoicePayment
    {
        if (! $data->paymentMethod->isCompensation()) {
            throw new InvalidPaymentException('Only accounting offsets can be recorded by the compensation service.');
        }

        try {
            return DB::transaction(function () use ($invoice, $data): InvoicePayment {
                $invoice->refreshForUpdate();
                if ($invoice->trashed() || ! $invoice->status->canTransitionTo(InvoiceStatus::Paid)) {
                    throw new InvalidPaymentException('Payments can only be recorded for sent or overdue invoices.');
                }
                if (! $this->supportsCompensation($invoice)) {
                    throw new InvalidPaymentException('Accounting offsets are only available for posted invoices in the organization currency.');
                }

                $amountDue = $invoice->amountDue();
                if (! Money::isPositive($data->amount) || Money::compare($data->amount, $amountDue) > 0) {
                    throw new InvalidPaymentException('Payment must be positive and cannot exceed the invoice balance.');
                }

                $receivable = $this->receivableAccount($invoice);

                $payment = $data->matchesExistingEntry()
                    ? $this->matchExistingLine($invoice, $receivable, $data)
                    : $this->createOffsetEntry($invoice, $receivable, $data);

                if ($invoice->fresh()->isFullyPaid()) {
                    $invoice->update(['status' => InvoiceStatus::Paid]);
                    $this->letterSettledInvoice($invoice, $receivable);
                }

                $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoicePaymentRecorded, $payment);

                Log::info('Invoice accounting offset recorded', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $payment->id,
                    'transaction_line_id' => $payment->matched_transaction_line_id,
                    'amount' => $data->amount,
                    'organization_id' => $invoice->organization_id,
                ]);

                return $payment->load('journalEntry');
            });
        } catch (ModelNotFoundException $exception) {
            throw new InvalidPaymentException('The receivable or counter account could not be found for this organization.', previous: $exception);
        } catch (InvalidPaymentException $exception) {
            throw $exception;
        } catch (\DomainException $exception) {
            throw new InvalidPaymentException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Cancel an accounting offset. Matched entries are left untouched; an
     * offset entry created by Gäld is neutralised by a posted reversal.
     *
     * @throws InvalidPaymentException
     */
    public function cancel(Invoice $invoice, InvoicePayment $payment): InvoicePayment
    {
        try {
            return DB::transaction(function () use ($invoice, $payment): InvoicePayment {
                $invoice->refreshForUpdate();
                $payment = InvoicePayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

                if ($payment->invoice_id !== $invoice->id || $payment->organization_id !== $invoice->organization_id) {
                    throw new InvalidPaymentException('The payment does not belong to this invoice.');
                }
                if (! $payment->isCompensation()) {
                    throw new InvalidPaymentException('Only accounting offsets can be cancelled.');
                }
                if ($payment->isCancelled()) {
                    throw new InvalidPaymentException('This accounting offset is already cancelled.');
                }

                $payment->loadMissing('journalEntry', 'matchedTransactionLine');
                $this->unletter($payment);

                $reversalId = null;
                if ($this->createdOwnEntry($payment)) {
                    $original = $payment->journalEntry;
                    if ($original->archived_at !== null) {
                        throw new InvalidPaymentException('Archived offset entries cannot be reversed.');
                    }

                    $reversalDate = now()->toDateString();
                    $this->vatPeriodLocks->assertPeriodUnlocked($payment->organization_id, $reversalDate, $reversalDate);
                    $reversal = $this->ledgerService->reverseEntry(
                        $original,
                        "Cancellation of accounting offset for {$invoice->number}",
                        'compensation_reversal',
                        $reversalDate,
                    );
                    $this->ledgerService->postDraft($reversal);
                    $reversalId = $reversal->id;
                }

                $payment->update([
                    'cancelled_at' => now(),
                    'cancellation_journal_entry_id' => $reversalId,
                ]);

                if ($invoice->status === InvoiceStatus::Paid && ! $invoice->fresh()->isFullyPaid()) {
                    $isOverdue = $invoice->due_date?->isBefore(now()->startOfDay()) ?? false;
                    $invoice->update(['status' => $isOverdue ? InvoiceStatus::Overdue : InvoiceStatus::Sent]);
                }

                Log::info('Invoice accounting offset cancelled', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $payment->id,
                    'reversal_journal_entry_id' => $reversalId,
                    'organization_id' => $invoice->organization_id,
                ]);

                return $payment->fresh(['journalEntry', 'cancellationJournalEntry']);
            });
        } catch (InvalidPaymentException $exception) {
            throw $exception;
        } catch (\DomainException $exception) {
            throw new InvalidPaymentException($exception->getMessage(), previous: $exception);
        }
    }

    public function supportsCompensation(Invoice $invoice): bool
    {
        $invoice->loadMissing('organization');
        $ledgerCurrency = strtoupper((string) ($invoice->organization->currency ?: 'CHF'));

        return $invoice->type === InvoiceType::Invoice
            && $invoice->journal_entry_id !== null
            && strtoupper((string) ($invoice->currency ?: $ledgerCurrency)) === $ledgerCurrency;
    }

    private function matchExistingLine(Invoice $invoice, Account $receivable, RecordPaymentData $data): InvoicePayment
    {
        if ($data->transactionLineId === null) {
            throw new InvalidPaymentException('Select the ledger entry to match.');
        }

        // Serialise concurrent allocations of the same ledger line.
        $locked = TransactionLine::query()->whereKey($data->transactionLineId)->lockForUpdate()->first();
        $line = $locked === null ? null : $this->compatibleLinesQuery($invoice, $receivable)
            ->where('transaction_lines.id', $locked->id)
            ->first();

        if ($line === null) {
            throw new InvalidPaymentException('The selected ledger entry is not compatible with this invoice or is already matched.');
        }

        $available = Money::subtract((string) $line->credit, (string) ($line->getAttribute('allocated_amount') ?? '0'));
        if (Money::compare($data->amount, $available) > 0) {
            throw new InvalidPaymentException("The offset amount ({$data->amount}) exceeds the amount still available on the ledger entry ({$available}).");
        }

        $entry = $line->journalEntry;

        return InvoicePayment::create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'journal_entry_id' => $entry->id,
            'matched_transaction_line_id' => $line->id,
            'amount' => $data->amount,
            'payment_date' => $data->paymentDate,
            'payment_method' => $data->paymentMethod->value,
            'reference' => Str::limit($data->reference ?: (string) $entry->reference, 100, ''),
        ]);
    }

    private function createOffsetEntry(Invoice $invoice, Account $receivable, RecordPaymentData $data): InvoicePayment
    {
        if ($data->counterAccountId === null) {
            throw new InvalidPaymentException('Select the counter account of the offset.');
        }

        $counterAccount = Account::query()
            ->where('organization_id', $invoice->organization_id)
            ->where('is_active', true)
            ->whereKey($data->counterAccountId)
            ->first();

        if ($counterAccount === null || (int) $counterAccount->id === (int) $receivable->id) {
            throw new InvalidPaymentException('The counter account must be an active account other than the invoice receivable account.');
        }

        $reference = $data->reference ?: $this->nextOffsetReference($invoice);
        $entry = $this->ledgerService->postEntry($invoice->organization_id, new JournalEntryData(
            date: $data->paymentDate,
            reference: $reference,
            description: $data->description ?: "Accounting offset for {$invoice->number}",
            lines: [
                new JournalLineData(accountId: (string) $counterAccount->id, debit: $data->amount, credit: '0', description: 'Accounting offset'),
                new JournalLineData(accountId: (string) $receivable->id, debit: '0', credit: $data->amount, description: "Clear receivable {$invoice->number}"),
            ],
            type: self::OFFSET_ENTRY_TYPE,
        ));

        $receivableLine = $entry->lines->first(fn (TransactionLine $line): bool => (int) $line->account_id === (int) $receivable->id);

        return InvoicePayment::create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'journal_entry_id' => $entry->id,
            'matched_transaction_line_id' => $receivableLine->id,
            'amount' => $data->amount,
            'payment_date' => $data->paymentDate,
            'payment_method' => $data->paymentMethod->value,
            'reference' => $reference,
        ]);
    }

    /**
     * Posted receivable credit lines that can still settle the invoice, with
     * the amount already allocated to active offsets as `allocated_amount`.
     *
     * Excludes lines already lettered, the invoice/credit-note postings, classic
     * payment postings, bank movements, reversed entries and reversal entries.
     *
     * @return Builder<TransactionLine>
     */
    private function compatibleLinesQuery(Invoice $invoice, Account $receivable): Builder
    {
        $organizationId = $invoice->organization_id;

        return TransactionLine::query()
            ->select('transaction_lines.*')
            ->selectSub(
                DB::table('invoice_payments')
                    ->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('invoice_payments.matched_transaction_line_id', 'transaction_lines.id')
                    ->whereNull('invoice_payments.cancelled_at'),
                'allocated_amount',
            )
            ->join('journal_entries', 'journal_entries.id', '=', 'transaction_lines.journal_entry_id')
            ->where('journal_entries.organization_id', $organizationId)
            ->where('journal_entries.is_posted', true)
            ->where(fn ($query) => $query->whereNull('journal_entries.type')->orWhereNotIn('journal_entries.type', self::EXCLUDED_ENTRY_TYPES))
            ->where('transaction_lines.account_id', $receivable->id)
            ->where('transaction_lines.credit', '>', 0)
            ->whereNull('transaction_lines.lettrage_key')
            ->where(fn ($query) => $query->whereNull('transaction_lines.currency')->orWhere('transaction_lines.currency', strtoupper((string) $invoice->currency)))
            ->whereNotExists(fn (QueryBuilder $query) => $query->from('invoices')
                ->whereColumn('invoices.journal_entry_id', 'journal_entries.id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->from('invoice_payments')
                ->whereColumn('invoice_payments.journal_entry_id', 'journal_entries.id')
                ->whereNull('invoice_payments.matched_transaction_line_id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->from('bank_transactions')
                ->whereColumn('bank_transactions.journal_entry_id', 'journal_entries.id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->from('journal_entries as reversals')
                ->whereColumn('reversals.organization_id', 'journal_entries.organization_id')
                ->whereRaw("reversals.reference = 'REV-' || journal_entries.reference"))
            ->whereRaw(
                '(SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_payments.matched_transaction_line_id = transaction_lines.id AND invoice_payments.cancelled_at IS NULL) < transaction_lines.credit'
            );
    }

    private function receivableAccount(Invoice $invoice): Account
    {
        return $this->ledgerQuery->resolveAccount($invoice->organization_id, AccountCode::ACCOUNTS_RECEIVABLE);
    }

    private function nextOffsetReference(Invoice $invoice): string
    {
        $base = 'COMP-'.$invoice->number;
        $sequence = 0;

        do {
            $reference = $sequence === 0 ? $base : "{$base}-{$sequence}";
            $sequence++;
        } while ($this->ledgerQuery->isDuplicateReferenceAny($invoice->organization_id, $reference));

        return $reference;
    }

    private function createdOwnEntry(InvoicePayment $payment): bool
    {
        return $payment->journalEntry?->type === self::OFFSET_ENTRY_TYPE;
    }

    /**
     * Letter the receivable lines of a fully settled invoice when they balance.
     * Best effort: partially consumed ledger lines or mixed-currency settlements
     * simply stay open in the lettrage view.
     */
    private function letterSettledInvoice(Invoice $invoice, Account $receivable): void
    {
        $userId = auth()->id();
        if ($userId === null) {
            return;
        }

        $invoice->load('journalEntry.lines', 'payments.journalEntry.lines', 'payments.matchedTransactionLine');
        $lineIds = $invoice->journalEntry?->lines
            ->filter(fn (TransactionLine $line): bool => (int) $line->account_id === (int) $receivable->id)
            ->pluck('id')
            ->all() ?? [];

        foreach ($invoice->payments as $payment) {
            if ($payment->matchedTransactionLine !== null) {
                if (Money::compare((string) $payment->matchedTransactionLine->credit, (string) $payment->amount) !== 0) {
                    return;
                }
                $lineIds[] = $payment->matchedTransactionLine->id;

                continue;
            }

            foreach ($payment->journalEntry->lines ?? [] as $line) {
                if ((int) $line->account_id === (int) $receivable->id) {
                    $lineIds[] = $line->id;
                }
            }
        }

        try {
            $this->lettrage->letterLines($receivable, array_values(array_unique($lineIds)), (int) $userId);
        } catch (\InvalidArgumentException $exception) {
            Log::info('Invoice offset left unlettered', ['invoice_id' => $invoice->id, 'reason' => $exception->getMessage()]);
        }
    }

    private function unletter(InvoicePayment $payment): void
    {
        $key = $payment->matchedTransactionLine?->lettrage_key;
        if ($key === null) {
            return;
        }

        $lot = LettrageLot::query()
            ->where('organization_id', $payment->organization_id)
            ->where('account_id', $payment->matchedTransactionLine->account_id)
            ->where('letter_key', $key)
            ->where('is_reversed', false)
            ->first();

        if ($lot !== null) {
            $this->lettrage->unletter($lot);
        }
    }
}
