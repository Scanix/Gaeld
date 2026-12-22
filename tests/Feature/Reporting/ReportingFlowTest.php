<?php

namespace Tests\Feature\Reporting;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\Budget;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Expenses\Actions\ApproveExpenseAction;
use App\Domains\Expenses\Actions\CreateExpenseAction;
use App\Domains\Expenses\Actions\PostExpenseAction;
use App\Domains\Expenses\DTOs\CreateExpenseData;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\DTOs\InvoiceLineData;
use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\PaymentMethod;
use App\Domains\Invoicing\Services\InvoiceAccountingService;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Reporting\Services\DashboardService;
use App\Domains\Reporting\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class ReportingFlowTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-20 12:00:00');

        $this->setUpOrganization();

        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1020',
            'name' => 'Bank',
            'type' => AccountType::Asset->value,
        ]);
        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1100',
            'name' => 'Accounts Receivable',
            'type' => AccountType::Asset->value,
        ]);
        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '3000',
            'name' => 'Revenue',
            'type' => AccountType::Revenue->value,
        ]);
        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '6530',
            'name' => 'Software Expense',
            'type' => AccountType::Expense->value,
        ]);
        Account::create([
            'organization_id' => $this->organization->id,
            'code' => '2200',
            'name' => 'VAT Output',
            'type' => AccountType::Liability->value,
        ]);

        VatRate::create([
            'organization_id' => $this->organization->id,
            'name' => 'Standard',
            'rate' => 8.10,
            'code' => 'NORMAL',
            'is_default' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_dashboard_route_returns_inertia_response(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->has('revenue')
            ->has('expenses')
            ->has('monthlyBreakdown.monthIndices'));
    }

    public function test_profit_and_loss_route_returns_report_payload(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/profit-and-loss?from=2026-01-01&to=2026-03-31');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Reports/ProfitAndLoss')
            ->has('report')
            ->where('report.period.from', '2026-01-01')
            ->where('report.period.to', '2026-03-31'));
    }

    public function test_balance_sheet_route_returns_report_payload(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/balance-sheet?as_of_date=2026-03-31');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Reports/BalanceSheet')
            ->has('report')
            ->where('report.as_of_date', '2026-03-31'));
    }

    public function test_reporting_routes_reflect_real_financial_activity(): void
    {
        $this->seedFinancialActivity();

        $dashboard = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/dashboard');

        $dashboard->assertStatus(200);
        $dashboard->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('revenue', '1000.00')
            ->where('expenses', '200.00')
            ->where('cashBalance', '881.00')
            ->where('balance', '800.00')
            ->where('monthlyBreakdown.revenue.1', '1000.00')
            ->where('monthlyBreakdown.revenue.2', '0.00')
            ->where('monthlyBreakdown.expenses.2', '200.00')
            ->has('monthlyBreakdown.revenueItems.1', 1)
            ->has('monthlyBreakdown.expenseItems.2', 1)
            ->where('displayYear', 2026));

        $profitAndLoss = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/profit-and-loss?from=2026-01-01&to=2026-12-31');

        $profitAndLoss->assertStatus(200);
        $profitAndLoss->assertInertia(fn ($page) => $page
            ->component('Reports/ProfitAndLoss')
            ->where('report.total_revenue', '1000.00')
            ->where('report.total_expenses', '200.00')
            ->where('report.net_profit', '800.00'));
    }

    public function test_journal_only_dashboard_matches_signed_monthly_and_annual_results_and_budget(): void
    {
        $this->entry('2025-01-01', 'PRIOR-SALE', '1020', '3000', '80.00');
        $this->entry('2025-12-31', 'PRIOR-COST', '6530', '1020', '20.00');
        $this->entry('2026-01-01', 'SALE', '1020', '3000', '1000.41');
        $this->entry('2026-01-02', 'REBATE', '3000', '1020', '0.11');
        $this->entry('2026-01-03', 'COST', '6530', '1020', '110.13');
        $this->entry('2026-01-04', 'REFUND', '1020', '6530', '0.03');
        $this->entry('2026-02-01', 'CREDIT', '3000', '1020', '100.30');
        $this->entry('2026-02-02', 'REIMBURSEMENT', '1020', '6530', '120.11');

        foreach (['3000' => '300.00', '6530' => '100.00'] as $code => $monthly) {
            Budget::create([
                'organization_id' => $this->org->id,
                'account_id' => Account::where('code', (string) $code)->value('id'),
                'fiscal_year' => 2026,
                'monthly_amount' => $monthly,
            ]);
        }

        $metrics = app(DashboardService::class)->metrics($this->org->id);
        $annual = app(ReportingService::class)->profitAndLoss($this->org->id, '2026-01-01', '2026-12-31');
        $this->assertSame(2026, $metrics['displayYear']);
        $this->assertSame('900.00', $metrics['revenue']);
        $this->assertSame('-10.01', $metrics['expenses']);
        $this->assertSame('910.01', $metrics['balance']);
        $this->assertSame($annual['total_revenue'], $metrics['revenue']);
        $this->assertSame($annual['total_expenses'], $metrics['expenses']);
        $this->assertSame($annual['net_profit'], $metrics['balance']);
        $this->assertTrue($metrics['hasPreviousYearData']);
        $this->assertSame('80.00', $metrics['previousRevenue']);
        $this->assertSame('20.00', $metrics['previousExpenses']);
        $this->assertSame('60.00', $metrics['previousBalance']);

        $months = $metrics['monthlyBreakdown'];
        $this->assertSame(range(1, 12), $months['monthIndices']->all());
        $this->assertSame(['1000.30', '-100.30', ...array_fill(0, 10, '0.00')], $months['revenue']->all());
        $this->assertSame(['110.10', '-120.11', ...array_fill(0, 10, '0.00')], $months['expenses']->all());
        $this->assertStringContainsString('-100.30', $months['revenueItems'][1][0]);
        $this->assertStringContainsString('-120.11', $months['expenseItems'][1][0]);
        $this->assertSame('3600.00', $metrics['budgetSummary']['budgetedRevenue']);
        $this->assertSame('1200.00', $metrics['budgetSummary']['budgetedExpenses']);
        $this->assertSame($metrics['revenue'], $metrics['budgetSummary']['actualRevenue']);
        $this->assertSame($metrics['expenses'], $metrics['budgetSummary']['actualExpenses']);
    }

    public function test_split_postings_use_the_account_type_and_preserve_a_net_zero_comparison_year(): void
    {
        $this->entry('2025-05-01', 'SALE', '1020', '3000', '30.00');
        $this->entry('2025-05-02', 'CREDIT', '3000', '1020', '30.00');
        $otherIncome = Account::factory()->revenue()->create(['organization_id' => $this->org->id, 'code' => '8100']);
        $accounts = Account::pluck('id', 'code');
        app(LedgerService::class)->postEntry($this->org->id, new JournalEntryData(
            '2026-01-02', 'SPLIT', 'Net settlement', [
                new JournalLineData((string) $accounts['1020'], '90.00', '0.00'),
                new JournalLineData((string) $accounts['6530'], '10.00', '0.00'),
                new JournalLineData((string) $accounts['3000'], '0.00', '75.00'),
                new JournalLineData((string) $otherIncome->id, '0.00', '25.00'),
            ],
        ));

        $metrics = app(DashboardService::class)->metrics($this->org->id);
        $this->assertTrue($metrics['hasPreviousYearData']);
        $this->assertSame('0.00', $metrics['previousRevenue']);
        $this->assertSame('100.00', $metrics['revenue']);
        $this->assertSame('10.00', $metrics['expenses']);
        $this->assertCount(1, $metrics['monthlyBreakdown']['revenueItems'][0]);
        $this->assertStringContainsString('100.00', $metrics['monthlyBreakdown']['revenueItems'][0][0]);
        $this->assertCount(1, $metrics['monthlyBreakdown']['expenseItems'][0]);
    }

    public function test_latest_result_year_survives_opening_balance_unposted_documents_and_unrelated_activity(): void
    {
        $this->entry('2025-12-31', 'SALE', '1020', '3000', '68.00');
        $this->entry('2026-01-01', 'OPENING-2026', '1020', '2200', '68.00');
        $this->entry('2026-01-02', 'TRANSFER', '1100', '1020', '8.00');
        $this->entry('2026-02-01', 'DRAFT', '6530', '1020', '50.00', draft: true);
        $this->entry('2027-01-01', 'FUTURE', '1100', '3000', '123.00');
        Expense::factory()->create(['organization_id' => $this->org->id, 'date' => '2026-03-01', 'amount' => '42.00']);

        $inactive = Account::factory()->revenue()->create(['organization_id' => $this->org->id, 'code' => '3100']);
        $this->entry('2025-10-01', 'OLD', '1100', '3100', '50.00');
        $this->entry('2026-02-01', 'DISABLED', '1100', '3100', '500.00');
        $inactive->update(['is_active' => false]);

        $context = app(CurrentOrganization::class);
        $other = Organization::factory()->create();
        $context->set($other);
        try {
            Account::factory()->asset()->create(['organization_id' => $other->id, 'code' => '1020']);
            Account::factory()->revenue()->create(['organization_id' => $other->id, 'code' => '3000']);
            $this->entry('2025-11-01', 'OTHER-SALE', '1020', '3000', '400.00');
            $this->entry('2026-03-01', 'OTHER-YEAR', '1020', '3000', '450.00');
        } finally {
            $context->set($this->org);
        }

        $metrics = app(DashboardService::class)->metrics($this->org->id);
        $this->assertSame(2025, $metrics['displayYear']);
        $this->assertSame('68.00', $metrics['revenue']);
        $this->assertSame('68.00', $metrics['monthlyBreakdown']['revenue'][11]);
        $this->assertSame('0.00', $metrics['expenses']);
        $this->assertSame('60.00', $metrics['cashBalance']);
        $this->assertSame(1, $metrics['pendingExpenses']['count']);
        $this->assertFalse($metrics['hasPreviousYearData']);
        $this->assertNotContains('DRAFT', $metrics['recentTransactions']->pluck('reference'));
        $this->assertNotContains('OTHER-SALE', $metrics['recentTransactions']->pluck('reference'));
    }

    public function test_posting_and_reversing_a_draft_refreshes_warm_dashboard_and_report_caches(): void
    {
        $this->entry('2025-12-31', 'SALE', '1020', '3000', '80.00');
        $draft = $this->entry('2026-01-02', 'DRAFT', '6530', '1020', '20.25', draft: true);
        $orgId = $this->org->id;
        $dashboard = app(DashboardService::class);
        $reporting = app(ReportingService::class);
        $ledger = app(LedgerService::class);
        Cache::tags(["org:{$orgId}:dashboard"])->put("dashboard_metrics:v2:{$orgId}", ['displayYear' => 1999], 300);
        $this->assertSame(2025, $dashboard->metrics($orgId)['displayYear']);
        $this->assertSame('0.00', $reporting->profitAndLoss($orgId, '2026-01-01', '2026-12-31')['total_expenses']);

        $posted = $ledger->postDraft($draft);
        $metrics = $dashboard->metrics($orgId);
        $this->assertSame(2026, $metrics['displayYear']);
        $this->assertSame('80.00', $metrics['previousRevenue']);
        $this->assertSame('20.25', $metrics['expenses']);
        $this->assertSame('-20.25', $metrics['balance']);
        $this->assertSame('20.25', $reporting->profitAndLoss($orgId, '2026-01-01', '2026-12-31')['total_expenses']);

        $reversal = $ledger->reverseEntry($posted, date: '2026-02-01');
        $this->assertSame('20.25', $dashboard->metrics($orgId)['expenses']);
        $ledger->postDraft($reversal);
        $metrics = $dashboard->metrics($orgId);
        $this->assertSame('0.00', $metrics['expenses']);
        $this->assertSame('20.25', $metrics['monthlyBreakdown']['expenses'][0]);
        $this->assertSame('-20.25', $metrics['monthlyBreakdown']['expenses'][1]);
        $this->assertSame('0.00', $reporting->profitAndLoss($orgId, '2026-01-01', '2026-12-31')['total_expenses']);
    }

    private function entry(string $date, string $reference, string $debit, string $credit, string $amount, bool $draft = false): JournalEntry
    {
        $organizationId = app(CurrentOrganization::class)->id();
        $accounts = Account::whereIn('code', [$debit, $credit])->pluck('id', 'code');
        $entry = new JournalEntryData($date, $reference, $reference, [
            new JournalLineData((string) $accounts[$debit], $amount, '0.00'),
            new JournalLineData((string) $accounts[$credit], '0.00', $amount),
        ]);
        $ledger = app(LedgerService::class);

        return $draft
            ? $ledger->createDraft($organizationId, $entry)
            : $ledger->postEntry($organizationId, $entry);
    }

    private function seedFinancialActivity(): void
    {
        $customer = Contact::create([
            'organization_id' => $this->organization->id,
            'name' => 'Acme AG',
        ]);

        $vatRateId = VatRate::where('organization_id', $this->organization->id)->value('id');

        $invoice = app(CreateInvoiceAction::class)->execute(new CreateInvoiceData(
            organizationId: $this->organization->id,
            customerId: $customer->id,
            number: 'INV-2026-300',
            issueDate: '2026-02-10',
            dueDate: '2026-03-10',
            currency: 'CHF',
            notes: null,
            paymentTerms: '30 days',
            lines: [
                InvoiceLineData::fromArray([
                    'description' => 'Consulting',
                    'quantity' => 2,
                    'unit_price' => 500.00,
                    'vat_rate_id' => $vatRateId,
                ]),
            ],
        ));

        $invoice = app(FinalizeInvoiceAction::class)->execute($invoice);
        app(InvoiceAccountingService::class)->recordPayment($invoice, new RecordPaymentData(
            amount: (string) $invoice->total,
            paymentDate: '2026-03-05',
            paymentMethod: PaymentMethod::Bank,
            reference: 'PAY-INV-2026-300',
        ));

        $expense = app(CreateExpenseAction::class)->execute(CreateExpenseData::fromArray([
            'organization_id' => $this->organization->id,
            'category' => 'Software',
            'description' => 'Hosting',
            'amount' => 200.00,
            'vat_amount' => 0,
            'date' => '2026-03-06',
            'vendor' => 'Hetzner',
            'currency' => 'CHF',
        ]));

        $expense = app(ApproveExpenseAction::class)->execute($expense);
        app(PostExpenseAction::class)->execute($expense, '6530');
    }
}
