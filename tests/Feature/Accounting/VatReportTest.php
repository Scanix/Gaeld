<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Actions\PostVatSettlementAction;
use App\Domains\Accounting\Actions\YearEndClosingAction;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\VatEntryType;
use App\Domains\Accounting\Events\JournalEntryReversed;
use App\Domains\Accounting\Exceptions\VatPeriodLockedException;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Accounting\Services\VatPeriodLockService;
use App\Domains\Accounting\Services\VatReportService;
use App\Domains\Organizations\Enums\Role;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class VatReportTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private VatRate $vatRate;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-20 12:00:00');

        $this->setUpOrganization();

        // Chart of accounts required for VAT settlement
        Account::create(['organization_id' => $this->organization->id, 'code' => '1020', 'name' => 'Bank', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '1100', 'name' => 'Accounts Receivable', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '1170', 'name' => 'VAT Input (recoverable)', 'type' => AccountType::Asset->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '2200', 'name' => 'VAT Output', 'type' => AccountType::Liability->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '2201', 'name' => 'VAT Settlement', 'type' => AccountType::Liability->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '3000', 'name' => 'Revenue', 'type' => AccountType::Revenue->value]);
        Account::create(['organization_id' => $this->organization->id, 'code' => '6530', 'name' => 'Expense', 'type' => AccountType::Expense->value]);

        $this->vatRate = VatRate::create([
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

    private function createPostedJournalEntry(string $date = '2026-01-15'): JournalEntry
    {
        return JournalEntry::create([
            'organization_id' => $this->organization->id,
            'date' => $date,
            'reference' => 'TEST-'.uniqid(),
            'description' => 'Test entry',
            'is_posted' => true,
        ]);
    }

    private function createVatEntry(JournalEntry $journalEntry, VatEntryType $type, float $base, float $vat): VatEntry
    {
        return VatEntry::create([
            'journal_entry_id' => $journalEntry->id,
            'vat_rate_id' => $this->vatRate->id,
            'base_amount' => $base,
            'vat_amount' => $vat,
            'type' => $type->value,
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    //  VatReportService unit-level tests
    // ──────────────────────────────────────────────────────────────

    public function test_vat_report_aggregates_output_vat_by_rate(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-02-10');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Output, 2000.00, 162.00);

        /** @var VatReportService $service */
        $service = app(VatReportService::class);
        $report = $service->generate($this->organization->id, '2026-01-01', '2026-03-31');

        $this->assertCount(1, $report['output_vat_by_rate']); // one rate
        $this->assertEquals('243.00', $report['total_output_vat']);
        $this->assertEquals('3000.00', $report['total_revenue']);
    }

    public function test_vat_report_aggregates_input_vat(): void
    {
        $je = $this->createPostedJournalEntry('2026-01-20');
        $this->createVatEntry($je, VatEntryType::Input, 500.00, 40.50);

        $service = app(VatReportService::class);
        $report = $service->generate($this->organization->id, '2026-01-01', '2026-03-31');

        $this->assertEquals('40.50', $report['input_vat']);
    }

    public function test_net_vat_equals_output_minus_input(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-01-20');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Input, 500.00, 40.50);

        $service = app(VatReportService::class);
        $report = $service->generate($this->organization->id, '2026-01-01', '2026-03-31');

        $expected = bcsub('81.00', '40.50', 2);
        $this->assertEquals($expected, $report['net_vat']);
        $this->assertEquals($expected, $report['vat_payable']);
    }

    public function test_vat_report_excludes_entries_outside_period(): void
    {
        $inPeriod = $this->createPostedJournalEntry('2026-01-15');
        $outOfPeriod = $this->createPostedJournalEntry('2025-12-31');

        $this->createVatEntry($inPeriod, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($outOfPeriod, VatEntryType::Output, 5000.00, 405.00);

        $service = app(VatReportService::class);
        $report = $service->generate($this->organization->id, '2026-01-01', '2026-03-31');

        $this->assertEquals('81.00', $report['total_output_vat']);
    }

    public function test_vat_report_excludes_unposted_entries(): void
    {
        $unpostedJe = JournalEntry::create([
            'organization_id' => $this->organization->id,
            'date' => '2026-01-15',
            'reference' => 'DRAFT-001',
            'description' => 'Draft entry',
            'is_posted' => false,
        ]);

        $this->createVatEntry($unpostedJe, VatEntryType::Output, 1000.00, 81.00);

        $service = app(VatReportService::class);
        $report = $service->generate($this->organization->id, '2026-01-01', '2026-03-31');

        $this->assertEquals('0.00', $report['total_output_vat']);
    }

    // ──────────────────────────────────────────────────────────────
    //  PostVatSettlementAction tests
    // ──────────────────────────────────────────────────────────────

    public function test_post_vat_settlement_creates_balanced_journal_entry(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-01-20');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Input, 500.00, 40.50);

        /** @var PostVatSettlementAction $action */
        $action = app(PostVatSettlementAction::class);
        $journalEntry = $action->execute($this->organization->id, '2026-01-01', '2026-03-31');

        $this->assertTrue($journalEntry->is_posted);
        $this->assertTrue($journalEntry->isBalanced());
    }

    public function test_post_vat_settlement_debits_2200_credits_1170(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-01-20');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Input, 500.00, 40.50);

        $action = app(PostVatSettlementAction::class);
        $journalEntry = $action->execute($this->organization->id, '2026-01-01', '2026-03-31');

        $lines = $journalEntry->lines->load('account');

        $debit2200 = $lines->first(fn ($l) => optional($l->account)->code === '2200');
        $credit1170 = $lines->first(fn ($l) => optional($l->account)->code === '1170');
        $credit2201 = $lines->first(fn ($l) => optional($l->account)->code === '2201');

        $this->assertNotNull($debit2200, '2200 line missing');
        $this->assertNotNull($credit1170, '1170 line missing');
        $this->assertNotNull($credit2201, '2201 line missing');

        $this->assertEquals('81.00', number_format((float) $debit2200->debit, 2, '.', ''));
        $this->assertEquals('0.00', number_format((float) $debit2200->credit, 2, '.', ''));

        $this->assertEquals('0.00', number_format((float) $credit1170->debit, 2, '.', ''));
        $this->assertEquals('40.50', number_format((float) $credit1170->credit, 2, '.', ''));
    }

    // ──────────────────────────────────────────────────────────────
    //  HTTP route tests
    // ──────────────────────────────────────────────────────────────

    public function test_vat_report_route_returns_inertia_response(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get(route('reports.vat', ['from_date' => '2026-01-01', 'to_date' => '2026-03-31']));

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->component('Reports/VatReport'));
    }

    public function test_vat_report_resolves_quarter_period_query(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get(route('reports.vat', ['period' => 'Q1 2024', 'year' => 2024]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Reports/VatReport')
            ->where('report.period.from', '2024-01-01')
            ->where('report.period.to', '2024-03-31'));
    }

    public function test_vat_report_export_pdf_returns_correct_content_type(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get(route('reports.vat.export', ['format' => 'pdf', 'from_date' => '2026-01-01', 'to_date' => '2026-03-31']));

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_vat_report_export_csv_returns_correct_content_type(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get(route('reports.vat.export', ['format' => 'csv', 'from_date' => '2026-01-01', 'to_date' => '2026-03-31']));

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_viewer_can_read_and_export_vat_but_cannot_post_a_settlement(): void
    {
        $entry = $this->createPostedJournalEntry();
        $this->createVatEntry($entry, VatEntryType::Output, 1000.00, 81.00);

        $viewer = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($viewer->id, ['role' => Role::Viewer->value]);
        $this->assignOrganizationRole($viewer, $this->organization, Role::Viewer->value);
        $this->actingAs($viewer)->withSession(['current_organization_id' => $this->organization->id]);

        $dates = ['from_date' => '2026-01-01', 'to_date' => '2026-03-31'];
        $this->get(route('reports.vat', $dates))->assertOk();
        $this->get(route('reports.vat.export', ['format' => 'csv'] + $dates))->assertOk()->assertStreamed();
        $this->get(route('reports.vat.export', ['format' => 'pdf'] + $dates))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson(route('reports.vat.settlement'), $dates)->assertForbidden();

        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseMissing('journal_entries', ['type' => 'vat_settlement']);
    }

    public function test_post_settlement_route_creates_journal_entry_and_redirects(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-01-20');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Input, 500.00, 40.50);

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->post(route('reports.vat.settlement'), [
                'from_date' => '2026-01-01',
                'to_date' => '2026-03-31',
            ]);

        $response->assertRedirect(route('reports.vat', [
            'from_date' => '2026-01-01',
            'to_date' => '2026-03-31',
        ]));

        $this->assertDatabaseHas('journal_entries', [
            'organization_id' => $this->organization->id,
            'reference' => 'VAT-SETTLEMENT-2026-01-01-2026-03-31',
            'is_posted' => true,
        ]);
    }

    public function test_post_settlement_route_validates_dates(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->post(route('reports.vat.settlement'), [
                'from_date' => '',
                'to_date' => '',
            ]);

        $response->assertSessionHasErrors(['from_date', 'to_date']);
    }

    public function test_post_settlement_route_accepts_from_to_aliases(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $je2 = $this->createPostedJournalEntry('2026-01-20');

        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);
        $this->createVatEntry($je2, VatEntryType::Input, 500.00, 40.50);

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->post(route('reports.vat.settlement'), [
                'from' => '2026-01-01',
                'to' => '2026-03-31',
            ]);

        $response->assertRedirect(route('reports.vat', [
            'from_date' => '2026-01-01',
            'to_date' => '2026-03-31',
        ]));
    }

    public function test_vat_report_marks_period_as_settled_after_posting(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);

        app(PostVatSettlementAction::class)->execute($this->organization->id, '2026-01-01', '2026-03-31');

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31');

        $response->assertInertia(fn ($page) => $page->where('report.is_settled', true));
    }

    public function test_vat_settlement_can_be_reposted_after_a_reversal(): void
    {
        $je1 = $this->createPostedJournalEntry('2026-01-15');
        $this->createVatEntry($je1, VatEntryType::Output, 1000.00, 81.00);

        $action = app(PostVatSettlementAction::class);
        $ledgerService = app(LedgerService::class);

        $settlement = $action->execute($this->organization->id, '2026-01-01', '2026-03-31');

        // Reversing the settlement should make the period appear un-settled again.
        $reversal = $ledgerService->reverseEntry($settlement, 'Correcting a mistake');
        $ledgerService->postDraft($reversal);

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31');
        $response->assertInertia(fn ($page) => $page->where('report.is_settled', false));

        // Re-posting for the same period should succeed under a versioned reference
        // instead of throwing a duplicate-reference error.
        $repost = $action->execute($this->organization->id, '2026-01-01', '2026-03-31');
        $this->assertSame('VAT-SETTLEMENT-2026-01-01-2026-03-31-v2', $repost->reference);

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31');
        $response->assertInertia(fn ($page) => $page->where('report.is_settled', true));
    }

    public function test_same_second_reposts_stay_settled_until_their_own_reversal_is_posted(): void
    {
        $this->createVatEntry($this->createPostedJournalEntry(), VatEntryType::Output, 1000.00, 81.00);
        $post = app(PostVatSettlementAction::class);
        $ledger = app(LedgerService::class);
        $this->actingAs($this->user)->withSession(['current_organization_id' => $this->organization->id]);
        $report = fn () => $this->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31');

        $first = $post->execute($this->organization->id, '2026-01-01', '2026-03-31');
        $ledger->postDraft($ledger->reverseEntry($first, 'Correction'));
        $second = $post->execute($this->organization->id, '2026-01-01', '2026-03-31');
        $this->assertTrue($first->created_at->equalTo($second->created_at));

        $draft = $ledger->reverseEntry($second, 'Second correction');
        $report()->assertInertia(fn ($page) => $page->where('report.is_settled', true));
        $ledger->postDraft($draft);
        $report()->assertInertia(fn ($page) => $page->where('report.is_settled', false));

        $third = $post->execute($this->organization->id, '2026-01-01', '2026-03-31');
        $this->assertSame('VAT-SETTLEMENT-2026-01-01-2026-03-31-v3', $third->reference);
        $report()->assertInertia(fn ($page) => $page->where('report.is_settled', true));
    }

    public function test_settled_vat_period_blocks_new_vat_entries_but_allows_other_ledger_entries(): void
    {
        $je = $this->createPostedJournalEntry('2026-01-15');
        $this->createVatEntry($je, VatEntryType::Output, 1000.00, 81.00);

        app(PostVatSettlementAction::class)->execute($this->organization->id, '2026-01-01', '2026-03-31');

        $entry = app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData(
            date: '2026-02-10',
            reference: 'VAT-LOCKED-ENTRY',
            description: 'Entry inside settled VAT period',
            lines: [
                new JournalLineData((string) Account::where('code', '1020')->firstOrFail()->id, '100.00', '0.00', 'Bank'),
                new JournalLineData((string) Account::where('code', '3000')->firstOrFail()->id, '0.00', '100.00', 'Revenue'),
            ],
        ));

        $this->assertTrue($entry->is_posted);
        $this->expectException(VatPeriodLockedException::class);
        VatEntry::create([
            'journal_entry_id' => $entry->id,
            'vat_rate_id' => $this->vatRate->id,
            'base_amount' => 100.00,
            'vat_amount' => 8.10,
            'type' => VatEntryType::Output,
        ]);
    }

    public function test_reversing_a_vat_settlement_unlocks_its_period(): void
    {
        $je = $this->createPostedJournalEntry('2026-01-15');
        $this->createVatEntry($je, VatEntryType::Output, 1000.00, 81.00);

        $settlement = app(PostVatSettlementAction::class)->execute(
            $this->organization->id,
            '2026-01-01',
            '2026-03-31',
        );
        $ledger = app(LedgerService::class);
        $reversal = $ledger->reverseEntry($settlement, 'Correcting the VAT settlement');
        $ledger->postDraft($reversal);

        $entry = $ledger->postEntry($this->organization->id, new JournalEntryData(
            date: '2026-02-10',
            reference: 'VAT-UNLOCKED-ENTRY',
            description: 'Corrected entry inside reopened VAT period',
            lines: [
                new JournalLineData((string) Account::where('code', '1020')->firstOrFail()->id, '100.00', '0.00', 'Bank'),
                new JournalLineData((string) Account::where('code', '3000')->firstOrFail()->id, '0.00', '100.00', 'Revenue'),
            ],
        ));

        $this->assertTrue($entry->is_posted);
    }

    public function test_http_settlement_reports_a_locked_period_without_creating_an_entry(): void
    {
        $je = $this->createPostedJournalEntry('2026-01-15');
        $this->createVatEntry($je, VatEntryType::Output, 1000.00, 81.00);

        app(PostVatSettlementAction::class)->execute(
            $this->organization->id,
            '2026-01-01',
            '2026-03-31',
        );

        $response = $this->actingAs($this->user)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->post(route('reports.vat.settlement'), [
                'from_date' => '2026-01-01',
                'to_date' => '2026-03-31',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', __('app.vat_period_locked'));
        $this->assertSame(1, JournalEntry::query()
            ->where('organization_id', $this->organization->id)
            ->where('type', 'vat_settlement')
            ->count());
    }

    public function test_another_organization_or_quarter_cannot_change_settlement_status(): void
    {
        $id = $this->organization->id;
        $other = Organization::factory()->create()->id;
        $client = $this->actingAs($this->user)->withSession(['current_organization_id' => $id]);
        $same = fn () => $client->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31');
        $row = ['date' => '2026-03-31', 'type' => 'vat_settlement', 'is_posted' => true, 'description' => 'synthetic',
            'reference' => 'VAT-SETTLEMENT-2026-01-01-2026-03-31', 'vat_period_start' => '2026-01-01', 'vat_period_end' => '2026-03-31'];
        JournalEntry::create(['organization_id' => $other] + $row);
        $same()->assertInertia(fn ($page) => $page->where('report.is_settled', false));
        JournalEntry::create(['organization_id' => $id] + $row);
        JournalEntry::create(['organization_id' => $other, 'date' => '2026-04-01', 'description' => 'synthetic reversal', 'is_posted' => true, 'reference' => 'REV-'.$row['reference']]);
        $same()->assertInertia(fn ($page) => $page->where('report.is_settled', true));
        $client->get('/reports/vat?from_date=2026-04-01&to_date=2026-06-30')->assertInertia(fn ($page) => $page->where('report.is_settled', false));
        $this->assertDatabaseCount('journal_entries', 3);
    }

    private function reversePostedVat(): void
    {
        $id = $this->organization->id;
        $ledger = app(LedgerService::class);
        $entry = $ledger->postEntry($id, new JournalEntryData(
            date: '2026-01-15',
            reference: 'TEST-SALE-2026',
            description: 'Synthetic sale',
            lines: [
                new JournalLineData((string) Account::where('code', '1020')->firstOrFail()->id, '1081.00', '0.00', 'Bank'),
                new JournalLineData((string) Account::where('code', '3000')->firstOrFail()->id, '0.00', '1000.00', 'Revenue'),
                new JournalLineData((string) Account::where('code', '2200')->firstOrFail()->id, '0.00', '81.00', 'VAT'),
            ],
        ));
        $this->createVatEntry($entry, VatEntryType::Output, 1000.00, 81.00);
        $first = app(PostVatSettlementAction::class)->execute($id, '2026-01-01', '2026-03-31');
        $ledger->postDraft($ledger->reverseEntry($first, 'Synthetic reversal'));
        $this->actingAs($this->user)->withSession(['current_organization_id' => $id]);
        $this->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31')->assertInertia(fn ($page) => $page->where('report.is_settled', false));
    }

    public function test_year_end_shows_reopened_quarters_until_a_new_settlement_is_posted(): void
    {
        $this->reversePostedVat();
        $this->get('/accounting/year-end-closing?year=2026')->assertOk()
            ->assertInertia(fn ($page) => $page->where('unsettledVatPeriods', ['Q1 2026']));

        app(PostVatSettlementAction::class)->execute($this->organization->id, '2026-01-01', '2026-03-31');

        $this->get('/accounting/year-end-closing?year=2026')->assertOk()
            ->assertInertia(fn ($page) => $page->where('unsettledVatPeriods', []));
    }

    public function test_year_end_refuses_a_reopened_quarter_before_checking_the_result_account(): void
    {
        $this->reversePostedVat();
        $this->assertFalse(Account::where('code', '9999')->exists());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(__('app.fiscal_year_unsettled_vat', ['year' => 2026, 'periods' => 'Q1 2026']));
        app(YearEndClosingAction::class)->execute($this->organization, ['year' => 2026, 'result_account_code' => '9999'], $this->user);
    }

    private function periodStatus(): VatPeriodLockService
    {
        return app(VatPeriodLockService::class);
    }

    private function historicalSettlement(?string $reference, ?string $start, ?string $end, bool $posted = true): JournalEntry
    {
        return JournalEntry::create([
            'organization_id' => $this->organization->id,
            'type' => 'vat_settlement', 'reference' => $reference, 'date' => '2026-03-31',
            'description' => 'Synthetic historical settlement', 'is_posted' => $posted,
            'vat_period_start' => $start, 'vat_period_end' => $end,
        ]);
    }

    private function vatSale(string $date): void
    {
        $this->createVatEntry($this->createPostedJournalEntry($date), VatEntryType::Output, 100.00, 8.10);
    }

    private function postFirstQuarter(): JournalEntry
    {
        $this->vatSale('2026-01-15');

        return app(PostVatSettlementAction::class)->execute($this->organization->id, '2026-01-01', '2026-03-31');
    }

    private function assertReviewRequired(): void
    {
        $org = $this->organization->id;
        $this->actingAs($this->user)->withSession(['current_organization_id' => $org])
            ->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31')
            ->assertInertia(fn ($page) => $page->where('report.is_settled', false)->where('report.settlement_status', 'review'));
        $this->assertSame(['Q1 2026'], $this->periodStatus()->unsettledQuarters($org, '2026-01-01', '2026-12-31'));
        $count = JournalEntry::count();
        $this->actingAs($this->user)->withSession(['current_organization_id' => $org])->post(route('reports.vat.settlement'), [
            'from_date' => '2026-01-01', 'to_date' => '2026-03-31',
        ])->assertSessionHas('error', __('app.vat_period_review'));
        $this->assertSame($count, JournalEntry::count());
    }

    public function test_vat_evidence_manual_reversal_reference_cannot_authorize_a_repost(): void
    {
        $first = $this->postFirstQuarter();
        JournalEntry::create([
            'organization_id' => $this->organization->id, 'reference' => 'REV-'.$first->reference,
            'date' => '2026-03-31', 'description' => 'Manual entry', 'is_posted' => true,
        ]);

        $this->assertTrue($this->periodStatus()->isLocked($this->organization->id, '2026-02-01'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_reversal_without_origin_event_is_not_proof_even_with_opposing_amounts(): void
    {
        $first = $this->postFirstQuarter();
        $ledger = app(LedgerService::class);
        $draft = Event::fakeFor(fn () => $ledger->reverseEntry($first), [JournalEntryReversed::class]);
        $ledger->postDraft($draft);

        $this->assertTrue($this->periodStatus()->isLocked($this->organization->id, '2026-01-01'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_changed_reversal_amounts_remain_locked(): void
    {
        $first = $this->postFirstQuarter();
        $ledger = app(LedgerService::class);
        $draft = $ledger->reverseEntry($first);
        $ledger->updateDraft($draft, new JournalEntryData(
            '2026-03-31', $draft->reference, 'Edited correction', [
                new JournalLineData((string) Account::where('code', '2200')->firstOrFail()->id, '0.00', '50.00'),
                new JournalLineData((string) Account::where('code', '2201')->firstOrFail()->id, '50.00', '0.00'),
            ],
        ));
        $ledger->postDraft($draft);

        $this->assertTrue($this->periodStatus()->isLocked($this->organization->id, '2026-03-31'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_changed_reference_has_a_trace_but_needs_review(): void
    {
        $first = $this->postFirstQuarter();
        $ledger = app(LedgerService::class);
        $draft = $ledger->reverseEntry($first);
        $draft->update(['reference' => 'EDITED']);
        $ledger->postDraft($draft);
        $this->assertFalse($this->periodStatus()->isSettled($this->organization->id, '2026-01-01', '2026-03-31'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_reversing_a_reversal_does_not_reopen_the_period_automatically(): void
    {
        $first = $this->postFirstQuarter();
        $ledger = app(LedgerService::class);
        $posted = $ledger->postDraft($ledger->reverseEntry($first));
        $second = $ledger->reverseEntry($posted);
        $this->assertFalse($this->periodStatus()->isLocked($this->organization->id, '2026-02-01'));
        $ledger->postDraft($second);

        $this->assertTrue($this->periodStatus()->isLocked($this->organization->id, '2026-02-01'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_versioned_reference_is_read_without_backfilling_missing_dates(): void
    {
        $this->vatSale('2026-01-31');
        $row = $this->historicalSettlement('VAT-SETTLEMENT-2026-01-01-2026-03-31-v2', null, null);
        $service = $this->periodStatus();
        $id = $this->organization->id;
        $this->assertTrue($service->isSettled($id, '2026-01-01', '2026-03-31'));
        $this->assertTrue($service->isLocked($id, '2026-01-15'));
        $this->assertFalse($service->isLocked($id, '2026-04-01'));
        $this->assertSame([], $service->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
        $this->assertNull($row->refresh()->vat_period_start);
        $this->assertNull($row->vat_period_end);
        $this->expectException(VatPeriodLockedException::class);
        $service->assertPeriodUnlocked($id, '2026-03-31', '2026-04-30');
    }

    public function test_vat_evidence_partial_or_conflicting_period_never_proves_coverage(): void
    {
        $this->vatSale('2026-01-31');
        $id = $this->organization->id;
        $service = $this->periodStatus();
        $this->historicalSettlement('VAT-SETTLEMENT-2026-01-01-2026-03-31', '2026-01-01', null);
        $this->assertTrue($service->isLocked($id, '2026-03-15'));
        $this->assertReviewRequired();

        $this->historicalSettlement('VAT-SETTLEMENT-2026-01-01-2026-03-31-v3', '2026-04-01', '2026-06-30');
        $this->assertFalse($service->isSettled($id, '2026-04-01', '2026-06-30'));
        $this->assertTrue($service->isLocked($id, '2026-05-12'));
        $this->assertFalse($service->isLocked($id, '2026-10-01'));
    }

    public function test_vat_evidence_no_reference_or_period_only_blocks_settlement_in_its_own_organization(): void
    {
        $this->vatSale('2026-01-15');
        $this->historicalSettlement(null, null, null);
        $this->assertReviewRequired();
        $other = Organization::factory()->create();
        $this->assertSame('open', $this->periodStatus()->status($other->id, '2026-01-01', '2026-03-31'));
        $this->assertFalse($this->periodStatus()->isLocked($this->organization->id, '2026-01-15'));
    }

    public function test_vat_evidence_unreadable_period_requires_review_without_guessing_a_date_for_ordinary_sales(): void
    {
        $this->vatSale('2026-01-15');
        $this->historicalSettlement('VAT-SETTLEMENT-2026-02-31-2026-04-01', null, null);
        $this->assertReviewRequired();
        $this->assertFalse($this->periodStatus()->isLocked($this->organization->id, '2027-05-01'));
        $this->vatSale('2027-05-01');
    }

    public function test_vat_evidence_monthly_ranges_cover_a_quarter_once_without_gaps(): void
    {
        $id = $this->organization->id;
        $this->vatSale('2026-01-03');
        $this->vatSale('2026-02-28');
        $this->vatSale('2026-03-31');
        $service = $this->periodStatus();
        $post = app(PostVatSettlementAction::class);
        $post->execute($id, '2026-01-01', '2026-01-31');
        $post->execute($id, '2026-03-01', '2026-03-31');
        $this->assertSame(['Q1 2026'], $service->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
        $this->actingAs($this->user)->withSession(['current_organization_id' => $id])
            ->get('/reports/vat?from_date=2026-01-01&to_date=2026-03-31')
            ->assertInertia(fn ($page) => $page->where('report.settlement_status', 'partial')->where('report.is_settled', false));
        $february = $post->execute($id, '2026-02-01', '2026-02-28');
        $this->assertTrue($service->isSettled($id, '2026-01-01', '2026-03-31'));
        $this->assertSame([], $service->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
        $ledger = app(LedgerService::class);
        $ledger->postDraft($ledger->reverseEntry($february));
        $this->assertSame(['Q1 2026'], $service->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
    }

    public function test_vat_evidence_one_day_gap_on_leap_day_prevents_closing(): void
    {
        $id = $this->organization->id;
        $this->vatSale('2024-02-03');
        $this->historicalSettlement('JAN-FEB', '2024-01-01', '2024-02-28');
        $this->historicalSettlement('MAR', '2024-03-01', '2024-03-31');
        $this->assertSame(['Q1 2024'], $this->periodStatus()->unsettledQuarters($id, '2024-01-01', '2024-03-31'));
        $this->historicalSettlement('LEAP', '2024-02-29', '2024-02-29');
        $this->assertSame([], $this->periodStatus()->unsettledQuarters($id, '2024-01-01', '2024-03-31'));
    }

    public function test_vat_evidence_overlapping_settlements_never_count_twice(): void
    {
        $this->postFirstQuarter();
        $this->historicalSettlement('DUPLICATE', '2026-01-15', '2026-01-31');
        $this->assertFalse($this->periodStatus()->isSettled($this->organization->id, '2026-01-01', '2026-03-31'));
        $this->assertReviewRequired();
    }

    public function test_vat_evidence_draft_activity_and_draft_settlements_do_not_count(): void
    {
        $draft = JournalEntry::create([
            'organization_id' => $this->organization->id, 'reference' => 'UNPOSTED',
            'date' => '2026-02-01', 'description' => 'Pending', 'is_posted' => false,
        ]);
        $this->createVatEntry($draft, VatEntryType::Output, 100.00, 8.10);
        $this->historicalSettlement('DRAFT', '2026-01-01', '2026-03-31', false);
        $id = $this->organization->id;
        $this->assertSame([], $this->periodStatus()->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
        $this->vatSale('2026-02-01');
        $this->assertSame(['Q1 2026'], $this->periodStatus()->unsettledQuarters($id, '2026-01-01', '2026-12-31'));
    }

    public function test_vat_evidence_shifted_fiscal_year_only_reads_the_intersecting_dates(): void
    {
        $id = $this->organization->id;
        $year = FiscalYear::factory()->for($this->organization)->create([
            'name' => 'Shifted', 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
        ]);
        $read = fn () => $this->actingAs($this->user)->withSession(['current_organization_id' => $id])
            ->get(route('accounting.closing', ['fiscal_year_id' => $year->id]));
        $this->vatSale('2026-01-31');
        $this->vatSale('2027-02-01');
        $read()->assertOk()->assertInertia(fn ($page) => $page->where('unsettledVatPeriods', []));
        $this->vatSale('2026-02-01');
        $this->vatSale('2027-01-31');
        $read()->assertInertia(fn ($page) => $page->where('unsettledVatPeriods', ['Q1 2026', 'Q1 2027']));
        $this->historicalSettlement('FIRST', '2026-02-01', '2026-03-31');
        $this->historicalSettlement('LAST', '2027-01-01', '2027-01-31');
        $read()->assertInertia(fn ($page) => $page->where('unsettledVatPeriods', []));
        $this->assertFalse($this->periodStatus()->isSettled($id, '2026-01-01', '2026-03-31'));
    }

    public function test_window_http_rejects_a_non_iso_alias_for_an_already_settled_period(): void
    {
        $this->postFirstQuarter();
        $response = $this->actingAs($this->user)->withSession(['current_organization_id' => $this->organization->id])
            ->post(route('reports.vat.settlement'), ['from' => '2026-1-01', 'to' => '2026-3-31']);
        $this->assertSame(1, JournalEntry::where('type', 'vat_settlement')->count());
        $response->assertSessionHasErrors(['from_date', 'to_date']);
    }

    public function test_window_rejects_noncanonical_boundaries_before_comparing_dates(): void
    {
        $this->postFirstQuarter();
        $id = $this->organization->id;
        $this->assertSame('review', $this->periodStatus()->status($id, '2026-1-01', '2026-3-31'));
        $this->expectException(VatPeriodLockedException::class);
        app(PostVatSettlementAction::class)->execute($id, '2026-1-01', '2026-3-31');
    }

    public function test_window_dates_cannot_be_reversed_or_impossible(): void
    {
        $id = $this->organization->id;
        $this->assertSame('review', $this->periodStatus()->status($id, '2026-02-29', '2026-03-01'));
        $this->assertSame('review', $this->periodStatus()->status($id, '2026-06-30', '2026-04-01'));
        $this->assertSame('open', $this->periodStatus()->status($id, '2024-02-29', '2024-02-29'));
    }

    public function test_window_a_partial_date_outside_the_reference_is_not_ignored(): void
    {
        $this->vatSale('2026-04-01');
        $this->historicalSettlement('VAT-SETTLEMENT-2026-01-01-2026-03-31', '2026-04-01', null);
        $id = $this->organization->id;
        $this->assertSame('review', $this->periodStatus()->status($id, '2026-04-01', '2026-06-30'));
        $this->assertTrue($this->periodStatus()->isLocked($id, '2026-04-01'));
        $this->assertFalse($this->periodStatus()->isLocked($id, '2026-04-02'));
        $this->expectException(VatPeriodLockedException::class);
        app(PostVatSettlementAction::class)->execute($id, '2026-04-01', '2026-06-30');
    }

    public function test_window_a_vat_line_cannot_be_moved_out_of_a_settled_entry(): void
    {
        $source = $this->createPostedJournalEntry('2026-01-15');
        $vat = $this->createVatEntry($source, VatEntryType::Output, 100, 8.10);
        app(PostVatSettlementAction::class)->execute($this->organization->id, '2026-01-01', '2026-03-31');
        $target = $this->createPostedJournalEntry('2026-04-01');
        $this->expectException(VatPeriodLockedException::class);
        try {
            $vat->update(['journal_entry_id' => $target->id]);
        } finally {
            $this->assertSame($source->id, $vat->refresh()->journal_entry_id);
        }
    }

    public function test_window_posting_a_draft_rechecks_its_vat_coverage(): void
    {
        $id = $this->organization->id;
        $ledger = app(LedgerService::class);
        $draft = $ledger->createDraft($id, new JournalEntryData('2026-02-10', 'DRAFT-VAT', 'Draft sale', [
            new JournalLineData((string) Account::where('code', '1020')->firstOrFail()->id, '108.10', '0.00'),
            new JournalLineData((string) Account::where('code', '3000')->firstOrFail()->id, '0.00', '100.00'),
            new JournalLineData((string) Account::where('code', '2200')->firstOrFail()->id, '0.00', '8.10'),
        ]));
        $this->createVatEntry($draft, VatEntryType::Output, 100, 8.10);
        $this->postFirstQuarter();
        $this->expectException(VatPeriodLockedException::class);
        try {
            $ledger->postDraft($draft);
        } finally {
            $this->assertFalse($draft->refresh()->is_posted);
        }
    }
}
