<?php

namespace App\Domains\Invoicing\Services;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\VatEntryType;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Services\CurrencyConversionService;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Api\Enums\WebhookEvent;
use App\Domains\Api\Services\WebhookService;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Exceptions\InvalidPaymentException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Models\InvoiceLine;
use App\Domains\Invoicing\Models\InvoicePayment;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Handles write operations for invoice accounting: posting ledger entries
 * and recording payments. Coordinates with LedgerService and applies
 * Swiss rounding to totals.
 */
class InvoiceAccountingService
{
    public function __construct(
        private WebhookService $webhooks,
        private LedgerService $ledgerService,
        private LedgerQueryService $ledgerQuery,
        private VatPeriodLockService $vatPeriodLocks,
        private CurrencyConversionService $currencies,
        private InvoiceBankAccountResolver $bankAccountResolver,
        private SwissQrInvoiceService $qrService,
        private InvoiceCompensationService $compensations,
    ) {}

    /**
     * Post the ledger entry for an invoice.
     *
     * Accounting effect (multi-VAT aware):
     *   Debit  1100 Accounts Receivable  (invoice total incl. VAT)
     *   Credit 3000 Revenue from Services (net amount per VAT group)
     *   Credit 2200 VAT Output Tax        (VAT amount per VAT group)
     *
     * For credit notes, debit/credit are reversed:
     *   Credit 1100 Accounts Receivable
     *   Debit  3000 Revenue from Services
     *   Debit  2200 VAT Output Tax
     *
     * Marks the invoice as Sent.
     */
    public function postToLedger(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice->refreshForUpdate();
            if ($invoice->trashed() || $invoice->status !== InvoiceStatus::Draft) {
                throw new InvalidInvoiceStateException("Only draft invoices can be finalized (current: {$invoice->status->value}).");
            }

            $orgId = $invoice->organization_id;
            $invoice->load('lines.vatRate', 'organization');

            $isCreditNote = $invoice->type === InvoiceType::CreditNote;
            // Legacy credits can store positive lines and a negative header total.
            $reverseLineSigns = $isCreditNote && Money::isNegative(Money::add($invoice->subtotal, $invoice->vat_amount));
            $ledgerCurrency = strtoupper((string) ($invoice->organization->currency ?: 'CHF'));
            $documentCurrency = strtoupper((string) ($invoice->currency ?: $ledgerCurrency));
            $rate = $this->currencies->rate(
                $orgId,
                $documentCurrency,
                $ledgerCurrency,
                $invoice->issue_date->toDateString(),
            );
            $toLedger = fn (string $amount): string => Money::round(Money::multiply($amount, $rate));

            $ar = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ACCOUNTS_RECEIVABLE);
            $revenue = $this->ledgerQuery->resolveAccount($orgId, AccountCode::REVENUE);
            $costCenterId = $this->revenueCostCenter($invoice, $revenue->id);

            $lines = [];

            // Group invoice lines by VAT rate to create separate revenue + VAT entries.
            // The receivable is the sum of those converted lines so rounding cannot
            // leave the entry unbalanced.
            $groupedByVat = $invoice->lines->groupBy(fn ($line) => $line->vat_rate_id ?? 'none');

            foreach ($groupedByVat as $vatRateId => $invoiceLines) {
                ['netAmount' => $netAmount, 'vatAmount' => $vatAmount] = $this->calculateGroupTotals($invoiceLines, $reverseLineSigns);
                $netAmount = $toLedger($netAmount);
                $vatAmount = $toLedger($vatAmount);

                // Revenue line: Credit for invoice, Debit for credit note
                if (! Money::isZero($netAmount)) {
                    $vatLabel = $vatRateId !== 'none' && $invoiceLines->first()->vatRate
                        ? " ({$invoiceLines->first()->vatRate->name})"
                        : '';
                    $lines[] = new JournalLineData(
                        accountId: (string) $revenue->id,
                        debit: $isCreditNote !== Money::isNegative($netAmount) ? Money::absoluteAmount($netAmount) : '0',
                        credit: $isCreditNote !== Money::isNegative($netAmount) ? '0' : Money::absoluteAmount($netAmount),
                        description: "Revenue{$vatLabel}",
                        costCenterId: $costCenterId,
                    );
                }

                // VAT line: Credit for invoice, Debit for credit note
                if (! Money::isZero($vatAmount)) {
                    $vatOutputAccount = $this->ledgerQuery->resolveAccount($orgId, AccountCode::VAT_OUTPUT);
                    $rateName = $invoiceLines->first()->vatRate->name ?? 'VAT';
                    $lines[] = new JournalLineData(
                        accountId: (string) $vatOutputAccount->id,
                        debit: $isCreditNote !== Money::isNegative($vatAmount) ? Money::absoluteAmount($vatAmount) : '0',
                        credit: $isCreditNote !== Money::isNegative($vatAmount) ? '0' : Money::absoluteAmount($vatAmount),
                        description: "VAT Output — {$rateName}",
                    );
                }
            }

            $invoiceTotal = '0';
            foreach ($lines as $line) {
                $invoiceTotal = Money::add($invoiceTotal, Money::subtract($line->credit, $line->debit));
            }
            array_unshift($lines, new JournalLineData(
                accountId: (string) $ar->id,
                debit: Money::isPositive($invoiceTotal) ? $invoiceTotal : '0',
                credit: Money::isNegative($invoiceTotal) ? Money::absoluteAmount($invoiceTotal) : '0',
                description: 'Accounts Receivable',
            ));

            $docType = $isCreditNote ? 'Credit Note' : 'Invoice';
            $fxNote = $documentCurrency === $ledgerCurrency
                ? ''
                : sprintf(' [%s %s @ %s %s]', $invoice->total, $documentCurrency, $rate, $ledgerCurrency);
            $journalEntry = $this->ledgerService->postEntry($orgId, new JournalEntryData(
                date: $invoice->issue_date->toDateString(),
                reference: $invoice->number,
                description: "{$docType} {$invoice->number} — ".($invoice->customer->name ?? 'N/A').$fxNote,
                lines: $lines,
            ));

            // Create VatEntry records for the VAT report
            foreach ($groupedByVat as $vatRateId => $invoiceLines) {
                if ($vatRateId === 'none') {
                    continue;
                }

                ['netAmount' => $netAmount, 'vatAmount' => $vatAmount] = $this->calculateGroupTotals($invoiceLines, $reverseLineSigns);
                $netAmount = $toLedger($netAmount);
                $vatAmount = $toLedger($vatAmount);

                if (! Money::isZero($vatAmount)) {
                    VatEntry::create([
                        'journal_entry_id' => $journalEntry->id,
                        'vat_rate_id' => $vatRateId,
                        'base_amount' => $isCreditNote ? Money::negate($netAmount) : $netAmount,
                        'vat_amount' => $isCreditNote ? Money::negate($vatAmount) : $vatAmount,
                        'type' => VatEntryType::Output,
                    ]);
                }
            }

            $invoice->update([
                'status' => InvoiceStatus::Sent,
                'journal_entry_id' => $journalEntry->id,
                ...$this->bankAccountResolver->attributesForIssue($invoice),
            ]);

            $this->qrService->ensureQrReference($invoice, $invoice->organization);

            $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoiceFinalized);

            return $invoice->fresh(['lines', 'customer', 'journalEntry.lines']);
        });
    }

    private function revenueCostCenter(Invoice $invoice, int $revenueAccountId): ?string
    {
        $organizationId = $invoice->organization_id;
        if ($invoice->type !== InvoiceType::CreditNote || $invoice->related_invoice_id === null) {
            $customer = $invoice->customer;

            return $customer?->organization_id === $organizationId
                ? CostCenterAssignment::active($organizationId, $customer->default_cost_center_id)
                : null;
        }

        // A linked credit reverses the issued allocation, including an unassigned or now inactive centre.
        $allocations = TransactionLine::query()
            ->where('account_id', $revenueAccountId)
            ->whereIn('journal_entry_id', Invoice::withTrashed()
                ->where('organization_id', $organizationId)
                ->whereKey($invoice->related_invoice_id)
                ->select('journal_entry_id'))
            ->whereHas('journalEntry', fn ($query) => $query->where('organization_id', $organizationId)->where('is_posted', true))
            ->distinct()
            ->pluck('cost_center_id');

        if ($allocations->count() !== 1) {
            throw new InvalidInvoiceStateException('Cannot identify the original invoice revenue allocation.');
        }

        return $allocations->first();
    }

    /**
     * @param  iterable<int, InvoiceLine>  $invoiceLines
     * @return array{netAmount: numeric-string, vatAmount: numeric-string}
     */
    private function calculateGroupTotals(iterable $invoiceLines, bool $reverseLineSigns): array
    {
        $netAmount = '0';
        $vatAmount = '0';

        foreach ($invoiceLines as $line) {
            if ($line->type === InvoiceLineType::Text) {
                continue;
            }

            $lineAmount = $reverseLineSigns ? Money::negate($line->amount) : $line->amount;
            $lineVat = $line->vat_amount ?? '0';
            $lineVatAmount = $reverseLineSigns ? Money::negate($lineVat) : $lineVat;

            if ($line->type === InvoiceLineType::Discount) {
                $netAmount = Money::subtract($netAmount, $lineAmount);
                $vatAmount = Money::subtract($vatAmount, $lineVatAmount);
            } else {
                $netAmount = Money::add($netAmount, $lineAmount);
                $vatAmount = Money::add($vatAmount, $lineVatAmount);
            }
        }

        return [
            'netAmount' => $netAmount,
            'vatAmount' => $vatAmount,
        ];
    }

    /**
     * Record a payment for an invoice with full payment tracking.
     *
     * Creates an InvoicePayment record and posts to ledger:
     *   Debit: Bank Account (1020)
     *   Credit: Accounts Receivable (1100)
     *
     * Supports partial payments. Invoice status is updated to PAID
     * when the full amount has been received.
     *
     * @throws ModelNotFoundException When account code not found
     */
    public function recordPayment(Invoice $invoice, RecordPaymentData $data): InvoicePayment
    {
        $bankAccountCode = $data->bankAccountCode ?? AccountCode::BANK_CASH;

        return DB::transaction(function () use ($invoice, $data, $bankAccountCode) {
            $invoice->refreshForUpdate();
            if ($invoice->trashed() || ! $invoice->status->canTransitionTo(InvoiceStatus::Paid)) {
                throw new InvalidPaymentException('Payments can only be recorded for sent or overdue invoices.');
            }

            $amountDue = $invoice->amountDue();
            if (! Money::isPositive($data->amount) || Money::compare($data->amount, $amountDue) > 0) {
                throw new InvalidPaymentException('Payment must be positive and cannot exceed the invoice balance.');
            }

            $orgId = $invoice->organization_id;

            $bankAccount = $this->ledgerQuery->resolveAccount($orgId, $bankAccountCode);
            $accountsReceivable = $this->ledgerQuery->resolveAccount($orgId, AccountCode::ACCOUNTS_RECEIVABLE);

            $invoice->loadMissing('organization');
            $ledgerCurrency = strtoupper((string) ($invoice->organization->currency ?: 'CHF'));
            $documentCurrency = strtoupper((string) ($invoice->currency ?: $ledgerCurrency));
            $receivableAmount = $data->amount;
            $ledgerAmount = $data->amount;
            $fxNote = '';

            if ($documentCurrency !== $ledgerCurrency) {
                $invoice->load('journalEntry.lines', 'payments.journalEntry.lines');
                if ($invoice->journalEntry === null) {
                    throw new InvalidPaymentException('Cannot settle a foreign invoice without its original ledger entry.');
                }

                $remainingReceivable = '0.00';
                $hasReceivable = false;
                foreach ($invoice->journalEntry->lines as $line) {
                    if ((string) $line->account_id === (string) $accountsReceivable->id) {
                        $hasReceivable = true;
                        $remainingReceivable = Money::add($remainingReceivable, Money::subtract($line->debit, $line->credit));
                    }
                }
                if (! $hasReceivable) {
                    throw new InvalidPaymentException('Cannot settle a foreign invoice without its original receivable posting.');
                }
                foreach ($invoice->payments as $payment) {
                    if ($payment->journalEntry === null) {
                        throw new InvalidPaymentException('Cannot settle a foreign invoice with a payment missing its ledger entry.');
                    }
                    foreach ($payment->journalEntry->lines as $line) {
                        if ((string) $line->account_id === (string) $accountsReceivable->id) {
                            $remainingReceivable = Money::subtract($remainingReceivable, Money::subtract($line->credit, $line->debit));
                        }
                    }
                }
                $receivableAmount = Money::compare($data->amount, $amountDue) === 0
                    ? $remainingReceivable
                    : Money::divideRounded(Money::multiply($remainingReceivable, $data->amount), $amountDue);

                try {
                    $converted = $this->currencies->convert($orgId, $documentCurrency, $ledgerCurrency, $data->amount, $data->paymentDate);
                } catch (\DomainException $exception) {
                    throw new InvalidPaymentException($exception->getMessage(), previous: $exception);
                }
                $ledgerAmount = $converted['amount'];
                $fxNote = sprintf(' [%s %s @ %s]', $data->amount, $documentCurrency, $converted['rate']);
            }

            $lines = [
                new JournalLineData(accountId: (string) $bankAccount->id, debit: $ledgerAmount, credit: '0', description: 'Bank deposit'),
                new JournalLineData(accountId: (string) $accountsReceivable->id, debit: '0', credit: $receivableAmount, description: 'Clear receivable'),
            ];
            $difference = Money::subtract($ledgerAmount, $receivableAmount);
            if (! Money::isZero($difference)) {
                try {
                    $financialExpenses = $this->ledgerQuery->resolveAccount($orgId, '6900');
                } catch (ModelNotFoundException $exception) {
                    throw new InvalidPaymentException('Add financial expenses account 6900 before recording a payment with an exchange difference.', previous: $exception);
                }
                $lines[] = new JournalLineData(
                    accountId: (string) $financialExpenses->id,
                    debit: Money::isNegative($difference) ? Money::absoluteAmount($difference) : '0',
                    credit: Money::isPositive($difference) ? $difference : '0',
                    description: 'Realized exchange difference',
                );
            }

            $paymentRef = $data->reference ?? 'PAY-'.$invoice->number.'-'.(InvoicePayment::query()->where('invoice_id', $invoice->id)->count() + 1);
            $journalEntry = $this->ledgerService->postEntry($orgId, new JournalEntryData(
                date: $data->paymentDate,
                reference: $paymentRef,
                description: "Payment received for {$invoice->number}{$fxNote}",
                lines: $lines,
            ));

            $payment = InvoicePayment::create([
                'organization_id' => $orgId,
                'invoice_id' => $invoice->id,
                'journal_entry_id' => $journalEntry->id,
                'amount' => $data->amount,
                'payment_date' => $data->paymentDate,
                'payment_method' => $data->paymentMethod->value,
                'reference' => $paymentRef,
            ]);

            // Check if invoice is fully paid
            if ($invoice->fresh()->isFullyPaid()) {
                $invoice->update(['status' => InvoiceStatus::Paid]);

                // A mixed settlement completed by this payment is lettered like a full offset.
                if ($this->compensations->hasActiveCompensation($invoice)) {
                    $this->compensations->letterSettledInvoice($invoice);
                }
            }

            $this->webhooks->dispatchInvoice($invoice, WebhookEvent::InvoicePaymentRecorded, $payment);

            return $payment->load('journalEntry');
        });
    }

    /**
     * Correct a payment date by reversing and reposting its ledger entry.
     */
    public function updatePaymentDate(Invoice $invoice, InvoicePayment $payment, string $paymentDate): InvoicePayment
    {
        if ($payment->invoice_id !== $invoice->id || $payment->organization_id !== $invoice->organization_id) {
            throw new \DomainException('The payment does not belong to this invoice.');
        }

        if ($payment->isCompensation() || $payment->isCancelled()) {
            throw new \DomainException('Accounting offsets cannot be redated; cancel the offset and record it again.');
        }

        $payment->loadMissing('journalEntry.lines');

        if ($payment->journalEntry === null) {
            throw new \DomainException('Cannot correct a payment without a journal entry.');
        }

        $oldDate = $payment->payment_date->toDateString();
        if ($oldDate === $paymentDate) {
            return $payment->fresh(['journalEntry']);
        }

        $this->vatPeriodLocks->assertPeriodUnlocked($payment->organization_id, $oldDate, $oldDate);
        $this->vatPeriodLocks->assertPeriodUnlocked($payment->organization_id, $paymentDate, $paymentDate);

        return DB::transaction(function () use ($invoice, $payment, $paymentDate, $oldDate): InvoicePayment {
            $original = $payment->journalEntry;

            if ($original->archived_at !== null) {
                throw new \DomainException('Archived payment entries cannot be corrected.');
            }

            $reversal = $this->ledgerService->reverseEntry(
                $original,
                "Correction of payment date for {$invoice->number}",
                'payment_date_correction',
                $oldDate,
            );
            $this->ledgerService->postDraft($reversal);

            $replacement = $this->ledgerService->postEntry(
                $payment->organization_id,
                new JournalEntryData(
                    date: $paymentDate,
                    reference: 'PAYDATE-'.$payment->id.'-'.Str::lower(Str::replace('-', '', Str::uuid()->toString())),
                    description: "Payment received for {$invoice->number} (date corrected)",
                    lines: $original->lines->map(fn ($line) => new JournalLineData(
                        accountId: (string) $line->account_id,
                        debit: (string) $line->debit,
                        credit: (string) $line->credit,
                        description: $line->description,
                    ))->all(),
                ),
            );

            $payment->update([
                'journal_entry_id' => $replacement->id,
                'payment_date' => $paymentDate,
            ]);

            return $payment->fresh(['journalEntry']);
        });
    }
}
