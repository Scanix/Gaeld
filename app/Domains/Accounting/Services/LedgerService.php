<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Events\JournalDraftCreated;
use App\Domains\Accounting\Events\JournalDraftPosted;
use App\Domains\Accounting\Events\JournalEntryPosted;
use App\Domains\Accounting\Events\JournalEntryReversed;
use App\Domains\Accounting\Exceptions\AlreadyPostedException;
use App\Domains\Accounting\Exceptions\DuplicateReferenceException;
use App\Domains\Accounting\Exceptions\FiscalYearClosedException;
use App\Domains\Accounting\Exceptions\InvalidEntryDataException;
use App\Domains\Accounting\Exceptions\UnbalancedEntryException;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Organizations\Models\Organization;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Core double-entry accounting service (write operations).
 *
 * Creates, posts, and reverses journal entries while enforcing balanced
 * debits/credits, unique references, and organization scoping.
 *
 * Read operations (balances, trial balance, account lookups) are in
 * LedgerQueryService.
 */
class LedgerService
{
    private const REFERENCE_PREFIX_REVERSAL = 'REV-';

    public function __construct(
        private LedgerQueryService $queryService,
    ) {}

    // ──────────────────────────────────────────────────────────────
    //  Core Posting
    // ──────────────────────────────────────────────────────────────

    /**
     * Post a journal entry with balanced debit/credit lines.
     *
     * This is the primary entry point for all ledger writes. Every debit
     * must have a matching credit — the method validates this before
     * persisting. The resulting JournalEntry is immediately marked as posted.
     *
     * @param  string  $organizationId  UUID of the owning organization
     * @param  JournalEntryData  $entry  Header + balanced lines
     * @return JournalEntry The posted journal entry with lines eager-loaded
     *
     * @throws UnbalancedEntryException When SUM(debit) ≠ SUM(credit)
     * @throws InvalidEntryDataException When amounts are zero or accounts invalid
     * @throws DuplicateReferenceException When a posted entry with the same reference already exists
     * @throws FiscalYearClosedException When the entry date falls in a closed fiscal year
     */
    public function postEntry(string $organizationId, JournalEntryData $entry, ?string $fiscalYearId = null): JournalEntry
    {
        $this->guardClosedFiscalYear($organizationId, $entry->date, $fiscalYearId);
        $this->validateBalance($entry->lines);
        $this->validateAccounts($organizationId, $entry->lines);
        $this->throwIfDuplicateReference($organizationId, $entry->reference);

        $journalEntry = $this->persistEntry($organizationId, $entry, true);

        JournalEntryPosted::dispatch($journalEntry);

        return $journalEntry;
    }

    /**
     * Create a draft journal entry (not yet posted).
     *
     * Drafts still enforce balance validation but are not visible
     * in account balances or trial-balance reports until posted.
     */
    public function createDraft(string $organizationId, JournalEntryData $entry): JournalEntry
    {
        $this->validateBalance($entry->lines);
        $this->validateAccounts($organizationId, $entry->lines);
        $this->throwIfDuplicateReference($organizationId, $entry->reference);

        $journalEntry = $this->persistEntry($organizationId, $entry, false);

        JournalDraftCreated::dispatch($journalEntry);

        return $journalEntry;
    }

    public function updateDraft(JournalEntry $journalEntry, JournalEntryData $entry): void
    {
        DB::transaction(function () use ($journalEntry, $entry): void {
            $draft = JournalEntry::query()->whereKey($journalEntry->id)->lockForUpdate()->firstOrFail();
            if ($draft->is_posted || $draft->archived_at !== null) {
                throw new InvalidEntryDataException('Only unarchived drafts can be edited.');
            }

            $this->validateBalance($entry->lines);
            $this->validateAccounts($draft->organization_id, $entry->lines);
            $draft->update([
                'date' => $entry->date,
                'reference' => $entry->reference,
                'description' => $entry->description,
            ]);
            $draft->lines()->delete();
            $this->persistLines($draft, $entry->lines);
        });
    }

    /**
     * Post a previously draft journal entry.
     *
     * @throws AlreadyPostedException When the entry is already posted
     * @throws UnbalancedEntryException When the entry lines are unbalanced
     */
    public function postDraft(JournalEntry $journalEntry): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry): JournalEntry {
            // Draft VAT does not enter a settlement until the draft is posted.
            // Take the same lock order as settlement and year-end closing.
            $hasVat = VatEntry::where('journal_entry_id', $journalEntry->id)->exists();
            if ($hasVat) {
                Organization::withoutGlobalScopes()->whereKey($journalEntry->organization_id)->sharedLock()->firstOrFail(['id']);
            }
            VatSettlementReversals::synchronizePosting($journalEntry);
            $lockedEntry = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedEntry->load('lines.account');

            if ($lockedEntry->is_posted) {
                throw new AlreadyPostedException('Journal entry is already posted.');
            }

            $this->guardClosedFiscalYear($lockedEntry->organization_id, $lockedEntry->date->toDateString());

            if ($hasVat) {
                $date = $lockedEntry->date->toDateString();
                app(VatPeriodLockService::class)->assertPeriodUnlocked($lockedEntry->organization_id, $date, $date);
            }

            if (! $lockedEntry->isBalanced()) {
                throw new UnbalancedEntryException('Journal entry is not balanced.');
            }

            $lockedEntry->update(['is_posted' => true]);
            $this->flushCache($lockedEntry->organization_id);
            JournalDraftPosted::dispatch($lockedEntry);

            return $lockedEntry->fresh(['lines.account']);
        });
    }

    /**
     * Delete an unposted journal entry and its lines.
     *
     * @throws AlreadyPostedException When the entry is already posted
     * @throws InvalidEntryDataException When the entry is archived
     */
    public function deleteDraft(JournalEntry $journalEntry): void
    {
        if ($journalEntry->archived_at !== null) {
            throw new InvalidEntryDataException('Archived journal entries cannot be deleted.');
        }

        if ($journalEntry->is_posted) {
            throw new AlreadyPostedException('Posted journal entries cannot be deleted.');
        }

        DB::transaction(function () use ($journalEntry): void {
            $journalEntry->lines()->delete();
            $journalEntry->delete();
        });
    }

    /**
     * Reverse a posted journal entry by creating a contra entry draft.
     *
     * Swaps debit ↔ credit on every line and creates a DRAFT entry
     * with a REV- reference prefix. User must explicitly post the draft
     * to finalize the reversal.
     *
     * @throws DuplicateReferenceException if this entry has already been reversed
     */
    public function reverseEntry(
        JournalEntry $journalEntry,
        ?string $description = null,
        ?string $type = null,
        ?string $date = null,
    ): JournalEntry {
        return DB::transaction(function () use ($journalEntry, $description, $type, $date): JournalEntry {
            $original = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $original->load('lines.account');

            if (! $original->is_posted) {
                throw new InvalidEntryDataException('Only posted journal entries can be reversed.');
            }

            $this->guardAllocatedToInvoiceSettlement($original);

            $reversalReference = self::REFERENCE_PREFIX_REVERSAL.$original->reference;
            $this->throwIfDuplicateReference($original->organization_id, $reversalReference);

            $lines = $original->lines->map(fn (TransactionLine $line) => new JournalLineData(
                accountId: (string) $line->account_id,
                debit: (string) $line->credit,
                credit: (string) $line->debit,
                description: 'Reversal: '.($line->description ?? ''),
                costCenterId: $line->cost_center_id,
            ))->all();

            $reversalEntry = $this->createDraft($original->organization_id, new JournalEntryData(
                date: $date ?? now()->toDateString(),
                reference: $reversalReference,
                description: $description ?? 'Reversal of '.$original->reference,
                lines: $lines,
                type: $type ?? 'reversal',
            ));

            JournalEntryReversed::dispatch($reversalEntry, $original);

            return $reversalEntry;
        });
    }

    /**
     * Refuse to reverse an entry whose lines still settle an invoice through
     * an active accounting offset: the invoice would stay paid against a
     * neutralised credit. The offset must be cancelled first.
     *
     * Callers hold the entry row lock, which offset matching also takes, so
     * matching and reversing the same entry are serialised.
     *
     * @throws InvalidEntryDataException
     */
    private function guardAllocatedToInvoiceSettlement(JournalEntry $journalEntry): void
    {
        $isAllocated = DB::table('invoice_payments')
            ->whereNull('cancelled_at')
            ->whereIn('matched_transaction_line_id', $journalEntry->lines->pluck('id'))
            ->exists();

        if ($isAllocated) {
            throw new InvalidEntryDataException(
                'This journal entry settles an invoice through an accounting offset. Cancel the offset on the invoice before reversing the entry.'
            );
        }
    }

    // ──────────────────────────────────────────────────────────────
    //  Cache Management
    // ──────────────────────────────────────────────────────────────

    /**
     * Flush all cached ledger data for an organization.
     *
     * Must be called after any journal entry mutation to maintain consistency.
     */
    public function flushCache(string $organizationId): void
    {
        Cache::tags(["org:{$organizationId}:ledger"])->flush();
        Cache::tags(["org:{$organizationId}:reports"])->flush();
        Cache::tags(["org:{$organizationId}:dashboard"])->flush();
    }

    // ──────────────────────────────────────────────────────────────
    //  Validation
    // ──────────────────────────────────────────────────────────────

    /**
     * Validate that all account IDs in the lines exist and belong to the organization.
     *
     * @param  JournalLineData[]  $lines
     *
     * @throws InvalidEntryDataException When an account is missing or belongs to another org
     */
    private function validateAccounts(string $organizationId, array $lines): void
    {
        $accountIds = array_unique(array_map(fn ($l) => $l->accountId, $lines));

        $existingCount = Account::where('organization_id', $organizationId)
            ->whereIn('id', $accountIds)
            ->count();

        if ($existingCount !== count($accountIds)) {
            throw new InvalidEntryDataException(
                'One or more accounts do not exist or do not belong to this organization.'
            );
        }
    }

    /**
     * Guard against duplicate references within the same organization.
     *
     * Null references are always allowed (e.g. bank imports without ref).
     *
     * @throws DuplicateReferenceException When an entry (posted or draft) with the same reference exists
     */
    private function throwIfDuplicateReference(string $organizationId, ?string $reference): void
    {
        if ($reference === null) {
            return;
        }

        if ($this->queryService->isDuplicateReferenceAny($organizationId, $reference)) {
            throw new DuplicateReferenceException(
                "A posted journal entry with reference '{$reference}' already exists in this organization."
            );
        }
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    private function persistEntry(string $organizationId, JournalEntryData $entry, bool $isPosted): JournalEntry
    {
        try {
            return DB::transaction(function () use ($organizationId, $entry, $isPosted) {
                $journalEntry = JournalEntry::create([
                    'organization_id' => $organizationId,
                    'date' => $entry->date,
                    'reference' => $entry->reference,
                    'description' => $entry->description,
                    'is_posted' => false,
                    'type' => $entry->type,
                ]);

                $this->persistLines($journalEntry, $entry->lines);

                if ($isPosted) {
                    $journalEntry->update(['is_posted' => true]);
                    $this->flushCache($organizationId);
                }

                return $journalEntry->load('lines.account');
            });
        } catch (QueryException $exception) {
            if ($this->isJournalReferenceConflict($exception)) {
                throw new DuplicateReferenceException(
                    "A journal entry with reference '{$entry->reference}' already exists in this organization.",
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }

    /** @param  JournalLineData[]  $lines */
    private function persistLines(JournalEntry $entry, array $lines): void
    {
        // New assignments are validated at intake. Historical reversals may retain inactive centres.
        $ids = array_unique(array_filter(array_column($lines, 'costCenterId'), static fn (?string $id): bool => $id !== null));
        if ($ids !== []) {
            $owned = CostCenter::query()
                ->where('organization_id', $entry->organization_id)
                ->whereIn('id', $ids)
                ->sharedLock()
                ->pluck('id');
            if ($owned->count() !== count($ids)) {
                throw new InvalidEntryDataException('One or more cost centres do not belong to this organization.');
            }
        }

        foreach ($lines as $line) {
            TransactionLine::create(['journal_entry_id' => $entry->id, ...$line->toArray()]);
        }
    }

    private function isJournalReferenceConflict(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23505'
            && str_contains($exception->getMessage(), 'journal_entries_organization_reference_unique');
    }

    /**
     * Validate that the sum of debits equals the sum of credits.
     *
     * Uses bcmath for precision — no floating-point rounding errors.
     *
     * @param  JournalLineData[]  $lines
     *
     * @throws UnbalancedEntryException When debits ≠ credits
     * @throws InvalidEntryDataException When all amounts are zero
     */
    private function validateBalance(array $lines): void
    {
        $totalDebit = '0';
        $totalCredit = '0';

        foreach ($lines as $line) {
            $totalDebit = Money::add($totalDebit, (string) $line->debit);
            $totalCredit = Money::add($totalCredit, (string) $line->credit);
        }

        if (Money::compare($totalDebit, $totalCredit) !== 0) {
            throw new UnbalancedEntryException(
                "Entry is not balanced: debit={$totalDebit}, credit={$totalCredit}"
            );
        }

        if (Money::isZero($totalDebit)) {
            throw new InvalidEntryDataException('Journal entry must have non-zero amounts.');
        }
    }

    /**
     * Prevent posting entries into a closed fiscal year.
     *
     * Prefers the fiscal_years table (date-range based) so long fiscal
     * years (Swiss law: up to 23 months) work correctly. Falls back to
     * the legacy calendar-year `closed_fiscal_years` array on Organization
     * for organizations that have not yet been migrated.
     *
     * @throws FiscalYearClosedException
     */
    private function guardClosedFiscalYear(
        string $organizationId,
        string $date,
        ?string $fiscalYearId = null,
    ): void {
        $timestamp = strtotime($date);
        $isoDate = $timestamp !== false ? date('Y-m-d', $timestamp) : date('Y-m-d');
        $year = $timestamp !== false ? (int) date('Y', $timestamp) : (int) date('Y');

        if ($fiscalYearId !== null) {
            $fiscalYear = FiscalYear::query()
                ->withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereKey($fiscalYearId)
                ->first();

            if ($fiscalYear !== null) {
                if ($fiscalYear->isClosed()) {
                    throw new FiscalYearClosedException($year);
                }

                $dateIsInFiscalYear = $fiscalYear->start_date->toDateString() <= $isoDate
                    && $fiscalYear->end_date->toDateString() >= $isoDate;

                if ($dateIsInFiscalYear) {
                    return;
                }
            }
        }

        $fiscalYear = FiscalYear::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->forDate($isoDate)
            ->first();

        if ($fiscalYear !== null) {
            if ($fiscalYear->isClosed()) {
                throw new FiscalYearClosedException($year);
            }

            return;
        }

        // Legacy fallback for orgs without fiscal_year records.
        $org = Organization::find($organizationId);

        if ($org && $org->isFiscalYearClosed($year)) {
            throw new FiscalYearClosedException($year);
        }
    }
}
