<?php

namespace App\Domains\Reporting\Services;

use App\Domains\Accounting\Constants\AccountCode;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Budget;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\VatReportService;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Expenses\Models\ReceiptScan;
use App\Domains\Expenses\Services\ExpenseService;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Invoicing\Queries\InvoiceReportingQuery;
use App\Domains\Organizations\Models\Organization;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Aggregates KPI data for the organization dashboard: revenue/expense
 * summaries, cash flow, outstanding invoices, and recent activity.
 */
class DashboardService
{
    public function __construct(
        private readonly LedgerQueryService $ledgerService,
        private readonly InvoiceReportingQuery $invoiceQuery,
        private readonly ExpenseService $expenseService,
        private readonly VatReportService $vatReportService,
        private readonly AgingReportService $agingReportService,
    ) {}

    // ──────────────────────────────────────────────────────────────
    //  Public API
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function metrics(string $organizationId): array
    {
        return Cache::tags(["org:{$organizationId}:dashboard"])->remember(
            "dashboard_metrics:v3:{$organizationId}",
            300, // 5 minutes
            fn () => $this->computeMetrics($organizationId)
        );
    }

    /**
     * Flush both the dashboard cache and the "reports" cache tag (P&L, Balance
     * Sheet, Cash Flow, Aging, VAT). Callers use this after any invoice/expense
     * mutation (create/update/approve/post/etc.), and several of those reports
     * (e.g. Aging) depend on invoice/expense state directly, not just posted
     * journal entries — flushing only the dashboard tag left them stale for
     * up to 30 minutes after e.g. approving an expense.
     */
    public function flushCache(string $organizationId): void
    {
        Cache::tags(["org:{$organizationId}:dashboard"])->flush();
        Cache::tags(["org:{$organizationId}:reports"])->flush();
    }

    // ──────────────────────────────────────────────────────────────
    //  Core Computation
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function computeMetrics(string $organizationId): array
    {
        $activityYear = $this->resolveDisplayYear($organizationId);
        $year = $activityYear ?? now()->year;
        $results = $this->yearlyResults($organizationId, $year);
        $recentTransactions = $this->recentTransactions($organizationId);
        $unpaidInvoices = $this->invoiceQuery->unpaidSummary($organizationId);
        $pendingExpenses = $this->expenseService->pendingSummary($organizationId);

        return [
            ...$results,
            'cashBalance' => $this->cashBalance($organizationId),
            'unpaidInvoices' => [
                'count' => $unpaidInvoices->count,
                'total' => $unpaidInvoices->total,
            ],
            'pendingExpenses' => [
                'count' => $pendingExpenses->count,
                'total' => $pendingExpenses->total,
            ],
            'recentTransactions' => $recentTransactions,
            'budgetSummary' => $this->budgetSummary($organizationId, $year, $results['revenue'], $results['expenses']),
            'vatSummary' => $this->currentQuarterVat($organizationId),
            'receivablesAging' => $this->agingSummary($organizationId),
            'pendingOcrScans' => $this->pendingOcrScans($organizationId),
            'displayYear' => $year,
            'isEmptyState' => $activityYear === null && $recentTransactions->isEmpty()
                && $unpaidInvoices->count === 0 && $pendingExpenses->count === 0,
        ];
    }

    // ──────────────────────────────────────────────────────────────
    //  Component Metrics
    // ──────────────────────────────────────────────────────────────

    private function cashBalance(string $organizationId): string
    {
        try {
            $bankAccount = $this->ledgerService->resolveAccount($organizationId, AccountCode::BANK_CASH);
        } catch (ModelNotFoundException) {
            return '0.00';
        }

        return $this->ledgerService->accountBalance($bankAccount->id);
    }

    /**
     * @return Collection<int, mixed>
     */
    private function recentTransactions(string $organizationId): Collection
    {
        return $this->ledgerService->recentEntries($organizationId)
            ->map(function (JournalEntry $entry) {
                return [
                    'id' => $entry->id,
                    'date' => $entry->date->toDateString(),
                    'description' => $entry->description,
                    'reference' => $entry->reference,
                    'amount' => $entry->lines->reduce(
                        fn (string $sum, TransactionLine $line) => Money::add($sum, $line->debit),
                        '0.00',
                    ),
                    'type' => $this->classifyTransactionType($entry),
                ];
            });
    }

    private function classifyTransactionType(JournalEntry $entry): string
    {
        $hasRevenue = $entry->lines->contains(fn ($line) => $line->account?->type === AccountType::Revenue);

        if ($hasRevenue) {
            return 'income';
        }

        $hasExpense = $entry->lines->contains(fn ($line) => $line->account?->type === AccountType::Expense);

        return $hasExpense ? 'expense' : 'transfer';
    }

    /**
     * Use one set of posted movements for the chart, annual totals and comparison.
     * Prior-year details are not needed in the dashboard payload.
     *
     * @return array{revenue: string, expenses: string, balance: string, previousRevenue: string, previousExpenses: string, previousBalance: string, hasPreviousYearData: bool, monthlyBreakdown: array<string, mixed>}
     */
    private function yearlyResults(string $organizationId, int $year): array
    {
        $months = array_fill(1, 12, [
            'revenue' => '0.00',
            'expenses' => '0.00',
            'revenueItems' => [],
            'expenseItems' => [],
        ]);
        $previous = ['revenue' => '0.00', 'expenses' => '0.00'];
        $hasPreviousYearData = false;
        $movements = $this->ledgerService->profitAndLossMovements(
            $organizationId, ($year - 1).'-01-01', $year.'-12-31',
        );

        foreach ($movements as $movement) {
            $isRevenue = $movement->type === AccountType::Revenue->value;
            $series = $isRevenue ? 'revenue' : 'expenses';
            $amount = $isRevenue
                ? Money::subtract((string) $movement->credit, (string) $movement->debit)
                : Money::subtract((string) $movement->debit, (string) $movement->credit);

            if ((int) substr($movement->date, 0, 4) !== $year) {
                $hasPreviousYearData = true;
                $previous[$series] = Money::add($previous[$series], $amount);

                continue;
            }

            $month = (int) substr($movement->date, 5, 2);
            if (! isset($months[$month])) {
                throw new \UnexpectedValueException('Invalid ledger month.');
            }
            $label = trim($movement->reference.' '.$movement->description);
            $detail = $label.': '.preg_replace('/\B(?=(\d{3})+\.)/', "'", $amount);
            if ($isRevenue) {
                $months[$month]['revenue'] = Money::add($months[$month]['revenue'], $amount);
                $months[$month]['revenueItems'][] = $detail;
            } else {
                $months[$month]['expenses'] = Money::add($months[$month]['expenses'], $amount);
                $months[$month]['expenseItems'][] = $detail;
            }
        }

        // Sales forecasts remain commercial indicators, independent of posting.
        $forecastInvoices = $this->invoiceQuery->sentOrOverdueDueInYear($organizationId, $year)
            ->groupBy(fn ($invoice) => Carbon::parse($invoice->due_date)->month);

        $monthly = collect($months)->map(function (array $actual, int $month) use ($forecastInvoices) {
            $forecast = $forecastInvoices->get($month, collect());

            return [
                ...$actual,
                'forecast' => $forecast->pluck('total')->reduce(Money::add(...), '0.00'),
                'forecastItems' => $forecast->map(fn ($i) => $i->number.': '.number_format((float) $i->total, 2, '.', "'"))->values(),
            ];
        });

        $revenue = $monthly->pluck('revenue')->reduce(Money::add(...), '0.00');
        $expenses = $monthly->pluck('expenses')->reduce(Money::add(...), '0.00');

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'balance' => Money::subtract($revenue, $expenses),
            'previousRevenue' => $previous['revenue'],
            'previousExpenses' => $previous['expenses'],
            'previousBalance' => Money::subtract($previous['revenue'], $previous['expenses']),
            'hasPreviousYearData' => $hasPreviousYearData,
            'monthlyBreakdown' => [
                'monthIndices' => $monthly->keys(),
                'revenue' => $monthly->pluck('revenue'),
                'expenses' => $monthly->pluck('expenses'),
                'forecast' => $monthly->pluck('forecast'),
                'revenueItems' => $monthly->pluck('revenueItems'),
                'expenseItems' => $monthly->pluck('expenseItems'),
                'forecastItems' => $monthly->pluck('forecastItems'),
            ],
        ];
    }

    /**
     * Budget vs actual summary for the current fiscal year.
     *
     * Returns null when no budgets are configured.
     *
     * @return array{budgetedRevenue: string, budgetedExpenses: string, actualRevenue: string, actualExpenses: string, revenueVariance: string, expenseVariance: string, monthsElapsed: int}|null
     */
    private function budgetSummary(string $organizationId, int $year, string $actualRevenue, string $actualExpenses): ?array
    {
        $budgets = Budget::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->forYear($year)
            ->whereHas('account', fn ($query) => $query
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->whereIn('type', [AccountType::Revenue->value, AccountType::Expense->value]))
            ->with('account:id,type')
            ->get();

        if ($budgets->isEmpty()) {
            return null;
        }

        $monthsElapsed = $this->computeMonthsElapsed($organizationId, $year);

        $budgetedRevenue = '0.00';
        $budgetedExpenses = '0.00';

        foreach ($budgets as $budget) {
            $annualBudget = Money::multiply2((string) $budget->monthly_amount, '12');

            if ($budget->account?->type === AccountType::Revenue) {
                $budgetedRevenue = Money::add($budgetedRevenue, $annualBudget);
            } elseif ($budget->account?->type === AccountType::Expense) {
                $budgetedExpenses = Money::add($budgetedExpenses, $annualBudget);
            }
        }

        // Pro-rated budget based on months elapsed
        $proRatedRevenue = Money::multiply2(Money::divide4($budgetedRevenue, '12'), (string) $monthsElapsed);
        $proRatedExpenses = Money::multiply2(Money::divide4($budgetedExpenses, '12'), (string) $monthsElapsed);

        return [
            'budgetedRevenue' => $budgetedRevenue,
            'budgetedExpenses' => $budgetedExpenses,
            'proRatedRevenue' => $proRatedRevenue,
            'proRatedExpenses' => $proRatedExpenses,
            'actualRevenue' => $actualRevenue,
            'actualExpenses' => $actualExpenses,
            'revenueVariance' => ! Money::isZero($proRatedRevenue)
                ? Money::multiply2(Money::divide4(Money::subtract($actualRevenue, $proRatedRevenue), $proRatedRevenue), '100')
                : '0.00',
            'expenseVariance' => ! Money::isZero($proRatedExpenses)
                ? Money::multiply2(Money::divide4(Money::subtract($actualExpenses, $proRatedExpenses), $proRatedExpenses), '100')
                : '0.00',
            'monthsElapsed' => $monthsElapsed,
        ];
    }

    /**
     * Compute months elapsed for a given fiscal year, respecting org fiscal_year_start.
     *
     * For past years returns the full duration (typically 12 months, but can be
     * up to 23 for Swiss long fiscal years). For the current fiscal year returns
     * the number of months elapsed since its start.
     */
    private function computeMonthsElapsed(string $organizationId, int $year): int
    {
        // Prefer a record from the fiscal_years table (handles long fiscal years).
        $fiscalYear = FiscalYear::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->forDate(Carbon::create($year, 6, 30)->toDateString())
            ->first();

        if ($fiscalYear !== null) {
            $fyStart = $fiscalYear->start_date->copy()->startOfDay();
            $fyEnd = $fiscalYear->end_date->copy()->endOfDay();
        } else {
            $org = Organization::find($organizationId);
            $startMonthDay = $org?->fiscal_year_start ?: '01-01';
            $parts = preg_split('/[\.\-\/]/', (string) $startMonthDay);
            $month = (int) ($parts[0] ?? 1);
            $day = (int) ($parts[1] ?? 1);
            if ($month < 1 || $month > 12) {
                $month = 1;
            }
            if ($day < 1 || $day > 31) {
                $day = 1;
            }

            $fyStart = Carbon::create($year, $month, $day)->startOfDay();
            $fyEnd = $fyStart->copy()->addYear()->subDay()->endOfDay();
        }

        $now = now();
        $totalMonths = (int) $fyStart->diffInMonths($fyEnd->copy()->addDay());

        if ($now->greaterThan($fyEnd)) {
            return max(1, $totalMonths);
        }

        if ($now->lessThan($fyStart)) {
            return 0;
        }

        return (int) $fyStart->diffInMonths($now->startOfMonth()) + 1;
    }

    /**
     * Current-quarter VAT liability summary.
     *
     * Returns null when no VAT entries exist for the quarter.
     *
     * @return array{vatPayable: string, quarterLabel: string, quarterEnd: string}|null
     */
    private function currentQuarterVat(string $organizationId): ?array
    {
        $now = now();
        $quarter = (int) ceil($now->month / 3);
        $fromMonth = ($quarter - 1) * 3 + 1;
        $from = Carbon::create($now->year, $fromMonth, 1)->toDateString();
        $to = Carbon::create($now->year, $fromMonth, 1)->endOfQuarter()->toDateString();

        $report = $this->vatReportService->generate($organizationId, $from, $to);

        // No VAT activity this quarter
        if ($report['total_revenue'] === '0.00' && $report['input_vat'] === '0.00') {
            return null;
        }

        return [
            'vatPayable' => $report['vat_payable'],
            'quarterLabel' => 'Q'.$quarter.' '.$now->year,
            'quarterEnd' => $to,
        ];
    }

    /**
     * Receivables aging summary with overdue totals per bracket.
     *
     * Returns null when there are no overdue receivables.
     *
     * @return array{overdueCount: int, totalOverdue: string, brackets: array<string, string>}|null
     */
    private function agingSummary(string $organizationId): ?array
    {
        $report = $this->agingReportService->generate($organizationId, 'receivables');

        $overdueBrackets = ['1_30', '31_60', '61_90', '90_plus'];
        $totalOverdue = '0.00';
        $overdueCount = 0;
        $bracketTotals = [];

        foreach ($overdueBrackets as $key) {
            $bracket = $report['brackets'][$key];
            $totalOverdue = Money::add($totalOverdue, $bracket['total']);
            $overdueCount += count($bracket['items']);
            $bracketTotals[$key] = $bracket['total'];
        }

        if (Money::isZero($totalOverdue)) {
            return null;
        }

        return [
            'overdueCount' => $overdueCount,
            'totalOverdue' => $totalOverdue,
            'brackets' => $bracketTotals,
        ];
    }

    /**
     * A balance-sheet opening or a newer unposted document must not hide the
     * latest posted result. With no result history, show the commercial activity.
     */
    private function resolveDisplayYear(string $organizationId): ?int
    {
        $throughDate = now()->endOfYear()->toDateString();
        $latest = $this->ledgerService->latestProfitAndLossDate($organizationId, $throughDate);

        if ($latest === null) {
            $latest = max(
                Expense::where('organization_id', $organizationId)->where('date', '<=', $throughDate)->max('date'),
                Invoice::where('organization_id', $organizationId)->where('issue_date', '<=', $throughDate)->max('issue_date'),
            );
        }

        return $latest === null ? null : (int) substr($latest, 0, 4);
    }

    private function pendingOcrScans(string $organizationId): int
    {
        return ReceiptScan::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->whereIn('status', ['pending', 'completed'])
            ->where('expires_at', '>', now())
            ->count();
    }
}
