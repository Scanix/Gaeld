<?php

namespace App\Domains\Accounting\Actions;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\FiscalYearStatus;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\ArchivePackageService;
use App\Domains\Accounting\Services\ClosingAccountsService;
use App\Domains\Accounting\Services\FiscalYearService;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Users\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Performs the full fiscal year-end closing workflow: resolves the fiscal
 * year, validates business rules, posts the closing journal entry, locks
 * the fiscal year, archives documents, and generates opening balances.
 */
class YearEndClosingAction
{
    public function __construct(
        private readonly ClosingAccountsService $closingAccounts,
        private readonly FiscalYearService $fiscalYears,
        private readonly LedgerService $ledger,
        private readonly GenerateOpeningBalancesAction $openingBalances,
        private readonly ArchivePackageService $packages,
        private readonly VatPeriodLockService $vatPeriods,
    ) {}

    /**
     * Execute the year-end closing for the given organisation.
     *
     * @param  array<string, mixed>  $validated  Validated fields from StoreYearEndClosingRequest
     *
     * @throws \RuntimeException when business rules prevent closing
     */
    public function execute(Organization $org, array $validated, User $actingUser): bool
    {
        // Read balances and VAT coverage after acquiring the same lock as
        // settlement posting. An in-flight reversal may reopen a quarter.
        [$nextYearCreated, $context] = DB::transaction(function () use ($org, $validated, $actingUser): array {
            $org = Organization::withoutGlobalScopes()->whereKey($org->id)->lockForUpdate()->firstOrFail();
            $orgId = $org->id;
            $year = (int) $validated['year'];

            $fiscalYear = $this->resolveFiscalYear($orgId, $year, $validated['fiscal_year_id'] ?? null);

            if ($fiscalYear !== null) {
                $year = (int) $fiscalYear->start_date->year;
                $from = $fiscalYear->start_date->toDateString();
                $to = $fiscalYear->end_date->toDateString();
            } else {
                $from = "{$year}-01-01";
                $to = "{$year}-12-31";
            }

            [$income, $expenses] = $this->closingAccounts->compute($orgId, $from, $to);

            if (empty(array_merge($income, $expenses))) {
                throw new \RuntimeException('No accounts to close for this period.');
            }

            $unsettled = $this->vatPeriods->unsettledQuarters($orgId, $from, $to);
            if (! empty($unsettled)) {
                throw new \RuntimeException(__('app.fiscal_year_unsettled_vat', [
                    'year' => $year,
                    'periods' => implode(', ', $unsettled),
                ]));
            }

            $resultAccount = Account::where('organization_id', $orgId)
                ->where('code', $validated['result_account_code'])
                ->first();

            if (! $resultAccount) {
                throw new \RuntimeException("Account '{$validated['result_account_code']}' not found.");
            }

            $closingReference = $this->resolveClosingReference($orgId, (string) $validated['reference']);

            $nextYearCreated = false;
            $lines = [];
            $netDebitOnResult = '0';
            $netCreditOnResult = '0';

            foreach ($income as $row) {
                if (Money::isZero((string) $row['balance'])) {
                    continue;
                }
                $lines[] = new JournalLineData(
                    accountId: (string) $row['account_id'],
                    debit: (string) $row['balance'],
                    credit: '0',
                    description: __('app.closing_line_description', ['year' => $year, 'code' => $row['code']]),
                );
                $netCreditOnResult = Money::add($netCreditOnResult, (string) $row['balance']);
            }

            foreach ($expenses as $row) {
                if (Money::isZero((string) $row['balance'])) {
                    continue;
                }
                $lines[] = new JournalLineData(
                    accountId: (string) $row['account_id'],
                    debit: '0',
                    credit: (string) $row['balance'],
                    description: __('app.closing_line_description', ['year' => $year, 'code' => $row['code']]),
                );
                $netDebitOnResult = Money::add($netDebitOnResult, (string) $row['balance']);
            }

            $lines[] = new JournalLineData(
                accountId: (string) $resultAccount->id,
                debit: $netDebitOnResult,
                credit: $netCreditOnResult,
                description: __('app.closing_result_description', ['year' => $year]),
            );

            $entry = new JournalEntryData(
                date: $validated['closing_date'],
                reference: $closingReference,
                description: __('app.closing_entry_description', ['year' => $year]),
                lines: $lines,
            );

            $journalEntry = $this->ledger->postEntry($orgId, $entry, $fiscalYear?->id);
            $journalEntry->update(['type' => 'year_end_closing']);

            $org->closeFiscalYear($year);

            if ($fiscalYear !== null) {
                $nextYearCreated = $this->fiscalYears->close($fiscalYear, $actingUser);
            }

            $this->openingBalances->execute($orgId, $year, $fiscalYear);
            foreach (['invoices' => 'issue_date', 'expenses' => 'date', 'journal_entries' => 'date'] as $table => $dateColumn) {
                DB::table($table)->where('organization_id', $orgId)->whereBetween($dateColumn, [$from, $to])
                    ->whereNull('archived_at')->update(['archived_at' => now()]);
            }
            DB::table('salary_slips')->where('organization_id', $orgId)->whereNull('archived_at')
                ->whereRaw('(period_year * 100 + period_month) BETWEEN ? AND ?', [(int) Carbon::parse($from)->format('Ym'), (int) Carbon::parse($to)->format('Ym')])
                ->update(['archived_at' => now()]);
            $capturePeriod = $fiscalYear ?? FiscalYear::create([
                'organization_id' => $orgId, 'name' => (string) $year, 'start_date' => $from, 'end_date' => $to,
                'status' => FiscalYearStatus::Closed, 'locked_at' => now(), 'locked_by_user_id' => $actingUser->id,
            ]);
            $this->packages->request($org, $capturePeriod, $actingUser, archivalPdf: null);

            return [$nextYearCreated, [
                'organization_id' => $orgId,
                'fiscal_year' => $year,
                'fiscal_year_id' => $fiscalYear?->id,
                'from_date' => $from,
                'to_date' => $to,
                'closing_date' => $validated['closing_date'],
                'reference' => $validated['reference'],
                'revenue_accounts_closed' => count($income),
                'expense_accounts_closed' => count($expenses),
            ]];
        });

        Log::info('Year-end closing completed', $context);

        return $nextYearCreated;
    }

    private function resolveClosingReference(string $orgId, string $baseReference): string
    {
        if (! JournalEntry::query()->where('organization_id', $orgId)->where('reference', $baseReference)->exists()) {
            return $baseReference;
        }

        $version = 2;
        do {
            $reference = "{$baseReference}-v{$version}";
            $version++;
        } while (JournalEntry::query()->where('organization_id', $orgId)->where('reference', $reference)->exists());

        return $reference;
    }

    private function resolveFiscalYear(string $orgId, int $year, ?string $fiscalYearId): ?FiscalYear
    {
        if ($fiscalYearId !== null) {
            $fy = FiscalYear::query()
                ->where('organization_id', $orgId)
                ->where('id', $fiscalYearId)
                ->first();
            if ($fy !== null) {
                return $fy;
            }
        }

        return FiscalYear::query()
            ->where('organization_id', $orgId)
            ->whereYear('start_date', $year)
            ->first();
    }
}
