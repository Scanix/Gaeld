<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Services\LedgerQueryService;
use App\Domains\Reporting\Services\AccountingExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as BladeView;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesAccountingFixtures;
use Tests\Traits\WithAuthenticatedOrganization;
use ZipArchive;

class TrialBalanceSidesTest extends TestCase
{
    use CreatesAccountingFixtures, RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
    }

    public static function accountTypes(): iterable
    {
        foreach (AccountType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('accountTypes')]
    public function test_trial_balance_uses_net_side_while_account_balance_keeps_its_normal_sign(AccountType $type): void
    {
        $accounts = Account::factory()->for($this->organization)->state(['type' => $type]);
        $first = $accounts->create(['code' => '4101']);
        $second = $accounts->create(['code' => '4102']);

        $this->postJournalEntry('2025-02-01', [
            $this->journalLine($first, '17.31', '0'),
            $this->journalLine($second, '0', '17.31'),
        ]);
        $this->postJournalEntry('2025-02-02', [
            $this->journalLine($second, '17.32', '0'),
            $this->journalLine($first, '0', '17.32'),
        ]);
        $this->postJournalEntry('2025-02-03', [
            $this->journalLine($first, '0.01', '0'),
            $this->journalLine($second, '0', '0.01'),
        ]);

        $ledger = app(LedgerQueryService::class);
        $orgId = $this->organization->id;
        $balances = $ledger->trialBalance($orgId, '2025-02-02');
        $this->assertSame(['4101', '4102'], array_column($balances, 'account_code'));
        $this->assertSame(['0', '0.01'], array_column($balances, 'debit'));
        $this->assertSame(['0.01', '0'], array_column($balances, 'credit'));
        $this->assertSame($type->isDebitNormal() ? '-0.01' : '0.01', $ledger->accountBalance($first->id, null, '2025-02-02'));
        $this->assertSame($type->isDebitNormal() ? '0.01' : '-0.01', $ledger->accountBalance($second->id, null, '2025-02-02'));
        $this->assertSame([], $ledger->trialBalance($orgId, '2025-02-03'));
    }

    public function test_equity_opening_debit_survives_the_screen_pdf_and_both_csv_exports(): void
    {
        Storage::fake('local');
        $accounts = Account::factory()->for($this->organization)->equity();
        $capital = $accounts->create(['code' => '2801', 'name' => 'Capital']);
        $deficit = $accounts->create(['code' => '2891', 'name' => 'Deficit']);
        $this->postJournalEntry('2025-01-01', [
            $this->journalLine($deficit, '43.27', '0'),
            $this->journalLine($capital, '0', '43.27'),
        ], 'OPENING-2025');

        $query = ['as_of_date' => '2025-12-31'];
        $this->actAsOrg()->get(route('accounting.trial-balance', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounting/TrialBalance')
                ->has('balances', 2)
                ->where('balances.0.account_code', '2801')
                ->where('balances.0.credit', '43.27')
                ->where('balances.1.account_code', '2891')
                ->where('balances.1.debit', '43.27'));

        $expected = "2801;Capital;equity;0;43.27\n2891;Deficit;equity;43.27;0";
        $csv = $this->get(route('accounting.trial-balance.export', $query + ['format' => 'csv']))
            ->assertOk()->assertDownload('trial-balance-2025-12-31.csv')->streamedContent();
        $this->assertStringEndsWith($expected, trim($csv));

        $pdfRows = [];
        View::composer('exports.trial-balance', function (BladeView $view) use (&$pdfRows): void {
            $pdfRows = $view->getData()['balances'];
        });
        $this->get(route('accounting.trial-balance.export', $query + ['format' => 'pdf']))
            ->assertOk()->assertDownload('trial-balance-2025-12-31.pdf');
        $this->assertSame(['0', '43.27'], array_column($pdfRows, 'debit'));
        $this->assertSame(['43.27', '0'], array_column($pdfRows, 'credit'));

        $path = app(AccountingExportService::class)->generateExport($this->organization->id, '2025');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $packagedCsv = $zip->getFromName('trial-balance.csv');
            $this->assertNotFalse($packagedCsv);
            $this->assertStringEndsWith($expected, trim($packagedCsv));
        } finally {
            $zip->close();
        }

        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('transaction_lines', 2);
    }
}
