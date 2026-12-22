<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only ledger queries: balances, trial balance, account lookups.
 *
 * Separated from LedgerService (which handles writes) so that
 * reporting, dashboard, and reconciliation code can depend on
 * queries without pulling in the full posting contract.
 */
class LedgerQueryService
{
    /**
     * Get the balance for an account within a date range.
     *
     * Asset and expense accounts return debit-normal balances (debits − credits).
     * Liability, equity, and revenue accounts return credit-normal (credits − debits).
     * Only posted entries are included.
     * Cumulative balances start at the latest full opening entry, which
     * replaces the preceding ledger history. Explicit ranges return movements.
     *
     * Results are cached per account + date range (tag: org:{orgId}:ledger).
     *
     * @param  int  $accountId  The account's primary key
     * @param  string|null  $fromDate  Start date (inclusive, Y-m-d)
     * @param  string|null  $toDate  End date (inclusive, Y-m-d)
     * @return string The calculated balance (bcmath-compatible string, 2 decimal places)
     */
    public function accountBalance(int $accountId, ?string $fromDate = null, ?string $toDate = null): string
    {
        $account = Account::findOrFail($accountId);
        $cacheKey = "account_balance:v2:{$accountId}:{$fromDate}:{$toDate}";
        $orgTag = "org:{$account->organization_id}:ledger";

        $calculateBalance = function () use ($accountId, $account, $fromDate, $toDate): string {
            $balanceFrom = $fromDate ?? $this->openingBalanceDate($account->organization_id, $toDate);
            $query = TransactionLine::where('account_id', $accountId)
                ->whereHas('journalEntry', function ($q) use ($balanceFrom, $toDate) {
                    $q->where('is_posted', true)
                        ->when($balanceFrom, fn ($q, $date) => $q->where('date', '>=', $date))
                        ->when($toDate, fn ($q, $date) => $q->where('date', '<=', $date));
                });

            $debits = (string) (clone $query)->sum('debit');
            $credits = (string) (clone $query)->sum('credit');

            return $this->isDebitNormalAccount($account->type)
                ? Money::subtract($debits, $credits)
                : Money::subtract($credits, $debits);
        };

        if ($account->getConnection()->transactionLevel() > 0) {
            return $calculateBalance();
        }

        return Cache::tags([$orgTag])->remember($cacheKey, now()->addHour(), $calculateBalance);
    }

    /**
     * Get the most recent posted journal entries for an organization.
     *
     * @return Collection<int, JournalEntry>
     */
    public function recentEntries(string $organizationId, int $limit = 10): Collection
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->with(['lines.account' => fn ($query) => $query->where('organization_id', $organizationId)])
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function latestProfitAndLossDate(string $organizationId, string $throughDate): ?string
    {
        return $this->profitAndLossQuery($organizationId)
            ->where('journal_entries.date', '<=', $throughDate)
            ->max('journal_entries.date');
    }

    /**
     * One row per entry and account type, so a split posting contributes once to
     * each affected series. Keep the database decimals intact for Money arithmetic.
     *
     * @return iterable<int, \stdClass>
     */
    public function profitAndLossMovements(string $organizationId, string $fromDate, string $toDate): iterable
    {
        return $this->profitAndLossQuery($organizationId)
            ->whereBetween('journal_entries.date', [$fromDate, $toDate])
            ->select('journal_entries.date', 'journal_entries.reference', 'journal_entries.description', 'accounts.type')
            ->selectRaw('SUM(transaction_lines.debit) AS debit, SUM(transaction_lines.credit) AS credit')
            ->groupBy('journal_entries.id', 'journal_entries.date', 'journal_entries.reference', 'journal_entries.description', 'accounts.type')
            ->orderBy('journal_entries.date')
            ->orderBy('journal_entries.id')
            ->toBase()
            ->cursor();
    }

    /** @return Builder<JournalEntry> */
    private function profitAndLossQuery(string $organizationId): Builder
    {
        return JournalEntry::where('journal_entries.organization_id', $organizationId)
            ->where('journal_entries.is_posted', true)
            ->join('transaction_lines', 'transaction_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'accounts.id', '=', 'transaction_lines.account_id')
            ->where('accounts.organization_id', $organizationId)
            ->where('accounts.is_active', true)
            ->whereIn('accounts.type', [AccountType::Revenue->value, AccountType::Expense->value]);
    }

    /**
     * Return the date string of the most recent posted journal entry, or null when none exist.
     */
    public function latestPostedEntryDate(string $organizationId): ?string
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->orderByDesc('date')
            ->value('date');
    }

    /**
     * Get trial balance for an organization.
     *
     * Returns non-zero net balances on their actual debit or credit side,
     * regardless of the account's normal side, ordered by code.
     * Results cached per organization (tag: org:{orgId}:ledger).
     *
     * @param  string  $organizationId  UUID of the organization
     * @param  string|null  $asOfDate  Cut-off date (inclusive)
     * @return array<array{account_code: string, account_name: string, account_type: AccountType|string, debit: string, credit: string}>
     */
    public function trialBalance(string $organizationId, ?string $asOfDate = null): array
    {
        $cacheKey = "trial_balance:v3:{$organizationId}:{$asOfDate}";
        $orgTag = "org:{$organizationId}:ledger";

        return Cache::tags([$orgTag])->remember($cacheKey, now()->addMinutes(30), function () use ($organizationId, $asOfDate) {
            $rows = $this->buildTrialBalanceQuery($organizationId, $asOfDate)->get();

            return $this->computeTrialBalances($rows);
        });
    }

    /**
     * Check whether a reference has already been used for a posted entry in this organization.
     */
    public function isDuplicateReference(string $organizationId, string $reference): bool
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->where('is_posted', true)
            ->exists();
    }

    /**
     * Check if ANY entry (draft or posted) with this reference exists
     */
    public function isDuplicateReferenceAny(string $organizationId, string $reference): bool
    {
        return JournalEntry::where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->exists();
    }

    /**
     * Resolve an account by its chart-of-accounts code within an organization.
     *
     * @throws ModelNotFoundException
     */
    public function resolveAccount(string $organizationId, string $code): Account
    {
        return Account::where('organization_id', $organizationId)
            ->where('code', $code)
            ->firstOrFail();
    }

    /**
     * @return Builder<Account>
     */
    private function buildTrialBalanceQuery(string $organizationId, ?string $asOfDate): Builder
    {
        $balanceFrom = $this->openingBalanceDate($organizationId, $asOfDate);

        return Account::where('accounts.organization_id', $organizationId)
            ->where('accounts.is_active', true)
            ->join('transaction_lines', 'transaction_lines.account_id', '=', 'accounts.id')
            ->join('journal_entries', function ($join) use ($balanceFrom, $asOfDate) {
                $join->on('journal_entries.id', '=', 'transaction_lines.journal_entry_id')
                    ->where('journal_entries.is_posted', true);
                if ($balanceFrom) {
                    $join->where('journal_entries.date', '>=', $balanceFrom);
                }
                if ($asOfDate) {
                    $join->where('journal_entries.date', '<=', $asOfDate);
                }
            })
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type')
            ->orderBy('accounts.code')
            ->selectRaw('accounts.id, accounts.code, accounts.name, accounts.type, COALESCE(SUM(transaction_lines.debit), 0) as total_debit, COALESCE(SUM(transaction_lines.credit), 0) as total_credit');
    }

    /**
     * Full opening entries replace prior balances for the whole organization,
     * including accounts omitted because their balance was zero.
     * Restatement entries are deltas and must not replace the opening date.
     */
    private function openingBalanceDate(string $organizationId, ?string $asOfDate): ?string
    {
        $opening = JournalEntry::where('organization_id', $organizationId)
            ->where('is_posted', true)
            ->where('reference', 'like', 'OPENING-%')
            ->when($asOfDate, fn ($query, $date) => $query->where('date', '<=', $date))
            ->orderByDesc('date')
            ->get(['date', 'reference'])
            ->first(fn (JournalEntry $entry): bool => preg_match('/^OPENING-\d{4}(?:-v\d+)?$/D', $entry->reference) === 1);

        return $opening?->date->toDateString();
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array<int, array{account_code: string, account_name: string, account_type: AccountType|string, debit: string, credit: string}>
     */
    private function computeTrialBalances(Collection $rows): array
    {
        $balances = [];

        foreach ($rows as $row) {
            $netDebit = Money::subtract((string) $row->total_debit, (string) $row->total_credit);
            if (Money::isZero($netDebit)) {
                continue;
            }

            $isDebit = Money::isPositive($netDebit);
            $balances[] = [
                'account_code' => $row->code,
                'account_name' => $row->name,
                'account_type' => $row->type,
                'debit' => $isDebit ? $netDebit : '0',
                'credit' => $isDebit ? '0' : Money::negate($netDebit),
            ];
        }

        return $balances;
    }

    private function isDebitNormalAccount(AccountType|string $type): bool
    {
        if ($type instanceof AccountType) {
            return $type->isDebitNormal();
        }

        return AccountType::from($type)->isDebitNormal();
    }
}
