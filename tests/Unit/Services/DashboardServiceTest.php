<?php

namespace Tests\Unit\Services;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Accounting\Services\VatReportService;
use App\Domains\Expenses\Services\ExpenseService;
use App\Domains\Invoicing\Queries\InvoiceReportingQuery;
use App\Domains\Reporting\Services\AgingReportService;
use App\Domains\Reporting\Services\DashboardService;
use App\Support\DTOs\SummaryResult;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgId = (string) Str::uuid();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();

        parent::tearDown();
    }

    public function test_metrics_aggregates_summaries_recent_entries_and_monthly_breakdown(): void
    {
        Carbon::setTestNow('2026-03-20 12:00:00');

        $ledgerService = Mockery::mock(LedgerQueryService::class);
        $invoiceService = Mockery::mock(InvoiceReportingQuery::class);
        $expenseService = Mockery::mock(ExpenseService::class);

        $bankAccount = new Account([
            'code' => '1020',
            'name' => 'Bank',
        ]);
        $bankAccount->id = 10;

        $invoiceService->shouldReceive('unpaidSummary')->once()->with($this->orgId)->andReturn(new SummaryResult(2, '700.00'));
        $expenseService->shouldReceive('pendingSummary')->once()->with($this->orgId)->andReturn(new SummaryResult(1, '120.00'));
        $ledgerService->shouldReceive('latestProfitAndLossDate')->once()->with($this->orgId, '2026-12-31')->andReturn('2026-03-04');
        $ledgerService->shouldReceive('profitAndLossMovements')->once()
            ->with($this->orgId, '2025-01-01', '2026-12-31')
            ->andReturn(collect([
                (object) ['date' => '2025-06-01', 'type' => 'revenue', 'reference' => 'SALE-1', 'description' => null, 'debit' => '0', 'credit' => '1200.00'],
                (object) ['date' => '2025-06-02', 'type' => 'expense', 'reference' => 'EXP-1', 'description' => null, 'debit' => '400.00', 'credit' => '0'],
                (object) ['date' => '2026-01-10', 'type' => 'revenue', 'reference' => 'SALE-2', 'description' => 'Consulting', 'debit' => '0', 'credit' => '1000.00'],
                (object) ['date' => '2026-01-12', 'type' => 'expense', 'reference' => 'EXP-2', 'description' => 'Hosting', 'debit' => '330.00', 'credit' => '0'],
                (object) ['date' => '2026-03-02', 'type' => 'revenue', 'reference' => 'SALE-3', 'description' => 'Services', 'debit' => '0', 'credit' => '500.00'],
                (object) ['date' => '2026-03-04', 'type' => 'expense', 'reference' => 'EXP-3', 'description' => 'Software', 'debit' => '120.00', 'credit' => '0'],
            ]));
        $ledgerService->shouldReceive('resolveAccount')->once()->with($this->orgId, '1020')->andReturn($bankAccount);
        $ledgerService->shouldReceive('accountBalance')->once()->with(10)->andReturn('800.00');
        $ledgerService->shouldReceive('recentEntries')->once()->with($this->orgId)->andReturn(collect([
            $this->makeEntry('je-1', '2026-03-02', 'Services', 'SALE-3', AccountType::Revenue, '500.00'),
            $this->makeEntry('je-2', '2026-03-04', 'Software', 'EXP-3', AccountType::Expense, '120.00'),
        ]));

        $invoiceService->shouldReceive('sentOrOverdueDueInYear')->once()->with($this->orgId, 2026)->andReturn(collect([
            (object) ['number' => 'INV-3', 'total' => '300.00', 'due_date' => '2026-03-25'],
        ]));

        $vatReportService = Mockery::mock(VatReportService::class);
        $vatReportService->shouldReceive('generate')->once()->andReturn([
            'total_revenue' => '0.00',
            'input_vat' => '0.00',
            'vat_payable' => '0.00',
        ]);

        $agingReportService = Mockery::mock(AgingReportService::class);
        $agingReportService->shouldReceive('generate')->once()->andReturn([
            'brackets' => [
                '1_30' => ['total' => '0.00', 'items' => []],
                '31_60' => ['total' => '0.00', 'items' => []],
                '61_90' => ['total' => '0.00', 'items' => []],
                '90_plus' => ['total' => '0.00', 'items' => []],
            ],
        ]);

        $service = new DashboardService($ledgerService, $invoiceService, $expenseService, $vatReportService, $agingReportService);

        $metrics = $service->metrics($this->orgId);

        $this->assertSame('1500.00', $metrics['revenue']);
        $this->assertSame('450.00', $metrics['expenses']);
        $this->assertSame('800.00', $metrics['cashBalance']);
        $this->assertSame('1050.00', $metrics['balance']);
        $this->assertTrue($metrics['hasPreviousYearData']);
        $this->assertSame('800.00', $metrics['previousBalance']);
        $this->assertSame(1, $metrics['pendingExpenses']['count']);
        $this->assertSame('120.00', $metrics['pendingExpenses']['total']);
        $this->assertSame(2, $metrics['unpaidInvoices']['count']);
        $this->assertSame('700.00', $metrics['unpaidInvoices']['total']);
        $this->assertSame('income', $metrics['recentTransactions']->first()['type']);
        $this->assertSame('500.00', $metrics['recentTransactions']->first()['amount']);
        $this->assertSame('2026-03-02', $metrics['recentTransactions']->first()['date']);
        $this->assertSame('expense', $metrics['recentTransactions']->last()['type']);
        $this->assertCount(12, $metrics['monthlyBreakdown']['monthIndices']);
        $this->assertSame('1000.00', $metrics['monthlyBreakdown']['revenue'][0]);
        $this->assertSame('120.00', $metrics['monthlyBreakdown']['expenses'][2]);
        $this->assertSame('300.00', $metrics['monthlyBreakdown']['forecast'][2]);
        $this->assertSame(2026, $metrics['displayYear']);
    }

    public function test_metrics_returns_zero_cash_balance_when_bank_account_is_missing(): void
    {
        Carbon::setTestNow('2026-03-20 12:00:00');

        $ledgerService = Mockery::mock(LedgerQueryService::class);
        $invoiceService = Mockery::mock(InvoiceReportingQuery::class);
        $expenseService = Mockery::mock(ExpenseService::class);

        $invoiceService->shouldReceive('unpaidSummary')->once()->andReturn(new SummaryResult(0, '0.00'));
        $expenseService->shouldReceive('pendingSummary')->once()->andReturn(new SummaryResult(0, '0.00'));
        $ledgerService->shouldReceive('latestProfitAndLossDate')->once()->with($this->orgId, '2026-12-31')->andReturn(null);
        $ledgerService->shouldReceive('profitAndLossMovements')->once()
            ->with($this->orgId, '2025-01-01', '2026-12-31')->andReturn(collect());
        $ledgerService->shouldReceive('resolveAccount')->once()->andThrow(new ModelNotFoundException);
        $ledgerService->shouldReceive('recentEntries')->once()->andReturn(collect());
        $invoiceService->shouldReceive('sentOrOverdueDueInYear')->once()->andReturn(collect());

        $vatReportService = Mockery::mock(VatReportService::class);
        $vatReportService->shouldReceive('generate')->once()->andReturn([
            'total_revenue' => '0.00',
            'input_vat' => '0.00',
            'vat_payable' => '0.00',
        ]);

        $agingReportService = Mockery::mock(AgingReportService::class);
        $agingReportService->shouldReceive('generate')->once()->andReturn([
            'brackets' => [
                '1_30' => ['total' => '0.00', 'items' => []],
                '31_60' => ['total' => '0.00', 'items' => []],
                '61_90' => ['total' => '0.00', 'items' => []],
                '90_plus' => ['total' => '0.00', 'items' => []],
            ],
        ]);

        $service = new DashboardService($ledgerService, $invoiceService, $expenseService, $vatReportService, $agingReportService);

        $metrics = $service->metrics($this->orgId);

        $this->assertSame('0.00', $metrics['cashBalance']);
        $this->assertTrue($metrics['recentTransactions']->isEmpty());
    }

    private function makeEntry(string $id, string $date, string $description, string $reference, AccountType $type, string $amount): JournalEntry
    {
        $income = $type === AccountType::Revenue;
        $line = new TransactionLine(['debit' => $income ? '0.00' : $amount, 'credit' => $income ? $amount : '0.00']);
        $line->setRelation('account', new Account(['code' => $income ? '3000' : '6530', 'type' => $type]));
        $bank = new TransactionLine(['debit' => $income ? $amount : '0.00', 'credit' => $income ? '0.00' : $amount]);
        $bank->setRelation('account', new Account(['code' => '1020', 'type' => AccountType::Asset]));

        $entry = new JournalEntry([
            'id' => $id,
            'date' => $date,
            'description' => $description,
            'reference' => $reference,
        ]);
        $entry->exists = true;
        $entry->setRelation('lines', new Collection([$line, $bank]));

        return $entry;
    }
}
