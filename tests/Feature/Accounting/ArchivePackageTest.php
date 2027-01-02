<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Contracts\ArchivePackageBuilder;
use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Enums\FiscalYearStatus;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\ArchiveOutbox;
use App\Domains\Accounting\Models\ArchivePackage;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\FiscalYear;
use App\Domains\Accounting\Models\IssuedDocumentFile;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Services\ArchiveAccessLog;
use App\Domains\Accounting\Services\ArchivePackageService;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\OrganizationDocumentStorageService;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Jobs\ProcessArchivePackage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;
use ZipArchive;

class ArchivePackageTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        Storage::fake('local');
        $this->year = FiscalYear::factory()->for($this->organization)->create([
            'start_date' => '2026-07-08', 'end_date' => '2027-12-31', 'status' => FiscalYearStatus::Operative,
        ]);
        $bank = Account::create(['organization_id' => $this->organization->id, 'code' => '1020', 'name' => 'Bank', 'type' => AccountType::Asset]);
        $income = Account::create(['organization_id' => $this->organization->id, 'code' => '3000', 'name' => 'Income', 'type' => AccountType::Revenue]);
        app(LedgerService::class)->postEntry($this->organization->id, new JournalEntryData(
            date: '2026-07-08', reference: 'OPEN', description: 'Exact amount',
            lines: [new JournalLineData(accountId: (string) $bank->id, debit: '1234.56', credit: '0'), new JournalLineData(accountId: (string) $income->id, debit: '0', credit: '1234.56')],
        ));
    }

    public function test_complete_frozen_package_deduplicates_and_exports_original_bytes(): void
    {
        $this->assertInstanceOf(ArchivePackageService::class, app(ArchivePackageBuilder::class));
        $path = 'receipts/'.$this->organization->id.'/evidence.txt';
        Storage::disk('local')->put($path, 'Original supporting document');
        Expense::factory()->for($this->organization)->create(['date' => '2026-08-01', 'receipt_path' => $path]);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year, $this->user);
        $same = $service->request($this->organization, $this->year, $this->user);
        $this->assertSame($package->id, $same->id);
        $this->assertSame('2037-12-31', $package->retention_until->toDateString());
        $this->assertCount(2, $package->snapshot['transaction_lines']);
        $this->assertSame('1234.56', $package->snapshot['transaction_lines'][0]['debit']);
        $this->assertDatabaseCount('archive_outbox', 1);
        app(OrganizationDocumentStorageService::class)->delete($this->organization, $path);
        Storage::disk('local')->assertExists($path);
        Account::where('code', '1020')->update(['name' => 'Changed live name']);
        $service->prepare($package);
        $this->assertSame('prepared', $package->fresh()->state);
        $this->assertTrue($service->verify($package)['valid']);
        $zipPath = $service->export($package);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $manifest = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('PDF', $manifest['report_profile']);
        $this->assertSame('native', $manifest['provenance']);
        $this->assertStringContainsString('Bank', $zip->getFromName('data/snapshot.json'));
        $source = $package->snapshot['original_sources'][0];
        $this->assertSame('Original supporting document', $zip->getFromName($source['package_path']));
        $this->assertStringStartsWith('%PDF', $zip->getFromName('reports/journal.pdf'));
        $zip->close();
        unlink($zipPath);
        $firstManifestHash = $package->fresh()->manifest_sha256;
        $service->prepare($package);
        $this->assertSame($firstManifestHash, $package->fresh()->manifest_sha256);
        $new = $service->request($this->organization, $this->year);
        $this->assertSame(2, $new->version);
        $this->assertTrue($service->verify($package)['valid']);
    }

    public function test_bank_selection_migration_keeps_existing_archive_bytes_until_payment_details_change(): void
    {
        $contact = Contact::factory()->for($this->organization)->create();
        $invoice = Invoice::factory()->for($this->organization)->for($contact, 'customer')->create([
            'issue_date' => '2026-08-01',
        ]);
        $bank = BankAccount::factory()->for($this->organization)->create();
        $service = app(ArchivePackageService::class);
        $disk = Storage::disk('local');
        $migration = require database_path('migrations/2026_11_30_090000_add_invoice_bank_account_selection.php');

        $migration->down();
        try {
            $original = $service->prepare($service->request($this->organization, $this->year));
            $manifest = $disk->get($original->package_path.'/manifest.json');
            $snapshot = $disk->get($original->package_path.'/data/snapshot.json');
        } finally {
            $migration->up();
        }

        $same = $service->request($this->organization, $this->year);
        $this->assertSame($original->id, $same->id);
        $this->assertSame($original->snapshot_sha256, $same->snapshot_sha256);

        $contact->update(['default_bank_account_id' => $bank->id]);
        $invoice->update(['bank_account_id' => $bank->id, 'issued_payment_details' => [
            'iban' => 'CH9300762011623852957', 'bic' => 'POFICHBEXXX', 'bank_name' => 'Test Bank',
        ]]);
        $current = $service->prepare($service->request($this->organization, $this->year));
        $this->assertSame($original->version + 1, $current->version);
        $this->assertSame((string) $bank->id, $current->snapshot['invoices'][0]['bank_account_id']);
        $this->assertSame('CH9300762011623852957', $current->snapshot['invoices'][0]['issued_payment_details']['iban']);
        $this->assertSame((string) $bank->id, $current->snapshot['contacts'][0]['default_bank_account_id']);
        $this->assertTrue($service->verify($current)['valid']);
        $this->assertTrue($service->verify($original)['valid']);
        $this->assertSame($manifest, $disk->get($original->package_path.'/manifest.json'));
        $this->assertSame($snapshot, $disk->get($original->package_path.'/data/snapshot.json'));
    }

    public function test_contact_center_migration_preserves_earlier_archives_and_captures_new_assignments(): void
    {
        $center = CostCenter::create(['organization_id' => $this->org->id, 'code' => 'A', 'name' => 'Members']);
        $contact = Contact::factory()->for($this->org)->create();
        $service = app(ArchivePackageService::class);
        $migration = require database_path('migrations/2026_12_15_000041_add_default_cost_center_id_to_contacts_table.php');
        $migration->down();
        try {
            $original = $service->prepare($service->request($this->org, $this->year));
            $this->assertArrayHasKey('cost_center_id', $original->snapshot['transaction_lines'][0]);
            $this->assertNull($original->snapshot['transaction_lines'][0]['cost_center_id']);
        } finally {
            $migration->up();
        }

        $same = $service->request($this->org, $this->year);
        $this->assertSame($original->id, $same->id);
        $this->assertSame($original->snapshot_sha256, $same->snapshot_sha256);

        $contact->update(['default_cost_center_id' => $center->id]);
        app(LedgerService::class)->postEntry($this->org->id, new JournalEntryData(
            date: '2026-08-01', reference: 'FEE', description: 'Membership',
            lines: [
                new JournalLineData(accountId: (string) Account::where('code', '1020')->sole()->id, debit: '50.00', credit: '0'),
                new JournalLineData(accountId: (string) Account::where('code', '3000')->sole()->id, debit: '0', credit: '50.00', costCenterId: (string) $center->id),
            ],
        ));
        $next = $service->prepare($service->request($this->org, $this->year));
        $this->assertSame($original->version + 1, $next->version);
        $this->assertSame((string) $center->id, $next->snapshot['contacts'][0]['default_cost_center_id']);
        $this->assertSame([null, null, null, (string) $center->id], array_column($next->snapshot['transaction_lines'], 'cost_center_id'));
        $this->assertTrue($service->verify($next)['valid']);
        $this->assertTrue($service->verify($original)['valid']);
    }

    public function test_optional_invoice_line_centers_preserve_unassigned_archive_bytes_until_an_assignment_is_recorded(): void
    {
        $center = CostCenter::create(['code' => 'A', 'name' => 'Members']);
        $invoice = Invoice::factory()->for($this->org)->create([
            'customer_id' => null, 'issue_date' => '2026-08-01', 'subtotal' => '25.00', 'total' => '25.00',
        ]);
        $line = $invoice->lines()->create(['type' => 'item', 'quantity' => 1, 'unit_price' => 25, 'amount' => '25.00', 'description' => 'Membership']);
        $service = app(ArchivePackageService::class);
        $migration = require database_path('migrations/2026_12_15_000616_add_cost_center_ids_to_invoice_lines_table.php');
        $migration->down();
        try {
            $old = $service->prepare($service->request($this->org, $this->year));
            $original = Storage::disk('local')->get($old->package_path.'/data/snapshot.json');
            $this->assertNotNull($original);
        } finally {
            $migration->up();
        }

        $unchanged = $service->request($this->org, $this->year);
        $this->assertSame($old->id, $unchanged->id);
        $this->assertSame($old->snapshot_sha256, $unchanged->snapshot_sha256);
        $line->forceFill(['cost_center_id' => $center->id, 'issued_cost_center_id' => $center->id])->save();
        $current = $service->prepare($service->request($this->org, $this->year));
        $this->assertSame($old->version + 1, $current->version);
        $this->assertSame((string) $center->id, $current->snapshot['invoice_lines'][0]['cost_center_id']);
        $this->assertSame((string) $center->id, $current->snapshot['invoice_lines'][0]['issued_cost_center_id']);
        $this->assertSame($original, Storage::disk('local')->get($old->package_path.'/data/snapshot.json'));
        $this->assertTrue($service->verify($old)['valid']);
        $this->assertTrue($service->verify($current)['valid']);
    }

    public function test_unused_customer_numbers_preserve_the_archive_until_one_is_recorded(): void
    {
        $contact = Contact::factory()->for($this->organization)->create();
        $service = app(ArchivePackageService::class);
        $migration = require database_path('migrations/2027_01_02_120000_add_customer_number_to_contacts_table.php');
        $migration->down();
        try {
            $old = $service->prepare($service->request($this->organization, $this->year));
        } finally {
            $migration->up();
        }

        $unchanged = $service->request($this->organization, $this->year);
        $this->assertSame($old->id, $unchanged->id);
        $this->assertSame($old->snapshot_sha256, $unchanged->snapshot_sha256);

        $contact->update(['customer_number' => '0042']);
        $current = $service->prepare($service->request($this->organization, $this->year));
        $this->assertSame($old->version + 1, $current->version);
        $this->assertSame('0042', $current->snapshot['contacts'][0]['customer_number']);
    }

    public function test_offset_migration_preserves_unchanged_payments_and_archives_cancelled_offsets(): void
    {
        $invoice = Invoice::factory()->for($this->organization)->create([
            'customer_id' => null, 'issue_date' => '2026-08-01', 'subtotal' => '50.00', 'total' => '50.00',
        ]);
        $invoice->payments()->create([
            'organization_id' => $this->organization->id, 'amount' => '20.00',
            'payment_date' => '2026-08-02', 'payment_method' => 'bank',
        ]);
        $migration = require database_path('migrations/2026_12_02_124504_add_compensation_fields_to_invoice_payments_table.php');
        $service = app(ArchivePackageService::class);
        $disk = Storage::disk('local');
        $migration->down();
        try {
            $old = $service->prepare($service->request($this->organization, $this->year));
            $manifest = $disk->get($old->package_path.'/manifest.json');
            $snapshot = $disk->get($old->package_path.'/data/snapshot.json');
        } finally {
            $migration->up();
        }

        $this->assertSame($old->id, $service->request($this->organization, $this->year)->id);
        $entry = JournalEntry::where('reference', 'OPEN')->sole();
        $line = $entry->lines()->where('credit', '>', 0)->sole();
        $offset = $invoice->payments()->create([
            'organization_id' => $this->organization->id, 'amount' => '30.00',
            'payment_date' => '2026-08-03', 'payment_method' => 'compensation',
            'matched_transaction_line_id' => $line->id, 'cancelled_at' => '2026-08-04 11:15:00',
            'cancellation_journal_entry_id' => $entry->id,
        ]);
        $current = $service->prepare($service->request($this->organization, $this->year));
        $this->assertSame($old->version + 1, $current->version);
        $payments = collect($current->snapshot['invoice_payments']);
        $this->assertSame($old->snapshot['invoice_payments'][0], $payments->sole('payment_method', 'bank'));
        $cancelled = $payments->sole('id', $offset->id);
        $this->assertSame((string) $line->id, $cancelled['matched_transaction_line_id']);
        $this->assertNotEmpty($cancelled['cancelled_at']);
        $this->assertSame($entry->id, $cancelled['cancellation_journal_entry_id']);
        $this->assertSame($manifest, $disk->get($old->package_path.'/manifest.json'));
        $this->assertSame($snapshot, $disk->get($old->package_path.'/data/snapshot.json'));
        $this->assertTrue($service->verify($old)['valid']);
        $this->assertTrue($service->verify($current)['valid']);
    }

    public function test_discount_migration_preserves_prepared_archive_and_deduplication_until_a_line_changes(): void
    {
        $migration = require database_path('migrations/2026_11_30_120000_add_discount_percent_to_invoice_lines.php');
        $service = app(ArchivePackageService::class);
        $disk = Storage::disk('local');
        $migration->down();
        try {
            $invoice = Invoice::factory()->for($this->organization)->create([
                'customer_id' => null, 'issue_date' => '2026-08-01', 'subtotal' => '20.00', 'total' => '20.00',
            ]);
            $line = $invoice->lines()->create([
                'type' => 'item', 'description' => 'Historical service', 'quantity' => 1,
                'unit_price' => '20.00', 'amount' => '20.00',
            ]);
            $old = $service->prepare($service->request($this->organization, $this->year));
            $originalSnapshot = $disk->get($old->package_path.'/data/snapshot.json');
            $originalManifest = $disk->get($old->package_path.'/manifest.json');
            $this->assertArrayNotHasKey('discount_percent', $old->snapshot['invoice_lines'][0]);
        } finally {
            $migration->up();
        }

        $this->assertSame('0.00', $line->refresh()->discount_percent);
        $this->assertSame($old->id, $service->request($this->organization, $this->year)->id);
        $this->assertTrue($service->verify($old)['valid']);

        $line->discount_percent = '12.50';
        $line->calculateAndSave();
        $invoice->recalculate();
        $new = $service->prepare($service->request($this->organization, $this->year));
        $this->assertSame($old->version + 1, $new->version);
        $this->assertNotSame($old->snapshot_sha256, $new->snapshot_sha256);
        $this->assertSame('12.50', $new->snapshot['invoice_lines'][0]['discount_percent']);
        $this->assertSame('17.50', $new->snapshot['invoice_lines'][0]['amount']);
        $this->assertSame($new->id, $service->request($this->organization, $this->year)->id);
        $this->assertTrue($service->verify($new)['valid']);

        $this->assertSame($originalSnapshot, $disk->get($old->package_path.'/data/snapshot.json'));
        $this->assertSame($originalManifest, $disk->get($old->package_path.'/manifest.json'));
        $this->assertSame(hash('sha256', $originalManifest), $old->fresh()->manifest_sha256);
        $this->assertTrue($service->verify($old)['valid']);
    }

    public function test_unit_migration_deduplicates_unchanged_lines_and_preserves_both_packages(): void
    {
        $migration = require database_path('migrations/2026_11_30_130000_add_unit_to_invoice_lines.php');
        $service = app(ArchivePackageService::class);
        $disk = Storage::disk('local');
        $migration->down();
        try {
            $invoice = Invoice::factory()->for($this->organization)->create([
                'customer_id' => null, 'issue_date' => '2026-08-01', 'subtotal' => '18.00', 'total' => '18.00',
            ]);
            $line = $invoice->lines()->create([
                'type' => 'item', 'description' => 'Work', 'quantity' => 2, 'unit_price' => 10,
                'discount_percent' => 10, 'amount' => '18.00',
            ]);
            $historical = $service->prepare($service->request($this->organization, $this->year));
            $manifest = $disk->get($historical->package_path.'/manifest.json');
            $snapshot = $disk->get($historical->package_path.'/data/snapshot.json');
            $this->assertArrayNotHasKey('unit', $historical->snapshot['invoice_lines'][0]);
        } finally {
            $migration->up();
        }

        $this->assertSame($historical->id, $service->request($this->organization, $this->year)->id);
        $line->update(['unit' => 'HUR']);
        $current = $service->prepare($service->request($this->organization, $this->year));
        $this->assertSame($historical->version + 1, $current->version);
        $this->assertSame('HUR', $current->snapshot['invoice_lines'][0]['unit']);
        $this->assertSame('10.00', $current->snapshot['invoice_lines'][0]['discount_percent']);
        $this->assertSame('18.00', $current->snapshot['invoice_lines'][0]['amount']);
        $this->assertSame($current->id, $service->request($this->organization, $this->year)->id);
        $this->assertSame($manifest, $disk->get($historical->package_path.'/manifest.json'));
        $this->assertSame($snapshot, $disk->get($historical->package_path.'/data/snapshot.json'));
        $this->assertTrue($service->verify($historical)['valid']);
        $this->assertTrue($service->verify($current)['valid']);
    }

    public function test_failed_zip_finalization_removes_only_the_export_and_allows_retry(): void
    {
        $disk = Storage::disk('local');
        $source = 'receipts/'.$this->organization->id.'/original.txt';
        $disk->put($source, 'Original receipt');
        Expense::factory()->for($this->organization)->create(['date' => '2026-08-01', 'receipt_path' => $source]);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year, $this->user);
        $service->prepare($package);
        $manifest = $package->fresh()->manifest_sha256;

        $writer = new class extends ZipArchive
        {
            public int $closeCalls = 0;

            public function close(): bool
            {
                $this->closeCalls++;
                parent::close();

                return false;
            }
        };
        $this->app->instance(ZipArchive::class, $writer);
        try {
            $service->export($package);
            $this->fail('The simulated finalization error must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cannot finish archive export.', $exception->getMessage());
        } finally {
            $this->app->forgetInstance(ZipArchive::class);
        }

        $this->assertSame(1, $writer->closeCalls);
        $this->assertSame([], $disk->files('archives/exports'));
        $this->assertSame('Original receipt', $disk->get($source));
        $this->assertSame($manifest, $package->fresh()->manifest_sha256);
        $this->assertTrue($service->verify($package)['valid']);
        $retry = $service->export($package);
        $this->assertFileExists($retry);
    }

    public function test_package_includes_versioned_instructions_policy_and_frozen_control_reports(): void
    {
        $audit = app(ArchiveAccessLog::class);
        $audit->record($this->organization->id, null, 'control.annual', $this->user, [
            'valid' => true, 'operator' => 'Appointed operator', 'restored_environment' => 'isolated-recovery',
            'package_hashes' => ['prior-package' => str_repeat('a', 64)],
        ]);
        $other = Organization::factory()->create();
        $audit->record($other->id, null, 'control.annual', metadata: ['private' => 'Other company control']);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year, $this->user);
        $audit->record($this->organization->id, null, 'control.daily', metadata: ['after_capture' => true]);
        $service->prepare($package);
        $disk = Storage::disk('local');
        $manifest = json_decode($disk->get($package->package_path.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $files = collect($manifest['files'])->keyBy('path');
        $policy = json_decode($disk->get($package->package_path.'/retention-policy.json'), true, 512, JSON_THROW_ON_ERROR);
        $readme = $disk->get($package->package_path.'/README.txt');
        $this->assertSame('1.0.0', $policy['schema_version']);
        $this->assertSame($package->retention_until->toIso8601String(), $policy['minimum_retention_until']);
        $this->assertFalse($policy['automatic_disposal']);
        $this->assertSame('policy', $files['retention-policy.json']['role']);
        $this->assertSame(hash('sha256', $readme), $files['README.txt']['sha256']);
        $this->assertStringContainsString('expected manifest SHA-256', $readme);
        $this->assertStringContainsString('independently protected catalog', $readme);
        $this->assertSame(['control.annual'], array_column($package->snapshot['archive_access_events'], 'action'));
        $report = $package->snapshot['archive_access_events'][0]['metadata'];
        $this->assertSame('isolated-recovery', $report['restored_environment']);
        $this->assertSame(str_repeat('a', 64), $report['package_hashes']['prior-package']);
        $this->assertStringNotContainsString('Other company control', $disk->get($package->package_path.'/data/snapshot.json'));
        $hash = $package->manifest_sha256;
        $service->prepare($package);
        $this->assertSame($hash, $package->refresh()->manifest_sha256);
        $this->assertTrue($service->verify($package)['valid']);
    }

    public function test_missing_or_changed_original_fails_closed_without_regeneration(): void
    {
        $path = 'receipts/'.$this->organization->id.'/lost.pdf';
        Storage::disk('local')->put($path, 'original');
        Expense::factory()->for($this->organization)->create(['date' => '2026-09-01', 'receipt_path' => $path]);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        Storage::disk('local')->put($path, 'replacement');
        try {
            $service->prepare($package);
            $this->fail('Changed originals must stop preparation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('changed since capture', $exception->getMessage());
        }
        $this->assertNull($package->fresh()->manifest_sha256);
        Storage::disk('local')->delete($path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Required original document is missing');
        $service->prepare($package);
    }

    /** @return array<string, array{string}> */
    public static function materialChangesAfterMissingOriginal(): array
    {
        return [
            'recovered original' => ['recovery'],
            'changed accounts' => ['accounting'],
            'operator retry' => ['operator'],
            'new control issue' => ['control'],
        ];
    }

    #[DataProvider('materialChangesAfterMissingOriginal')]
    public function test_failed_capture_deduplicates_automated_observations_and_preserves_history(string $change): void
    {
        $path = 'receipts/'.$this->organization->id.'/missing.pdf';
        Expense::factory()->for($this->organization)->create(['date' => '2026-09-01', 'receipt_path' => $path]);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $originalHash = $package->snapshot_sha256;
        $job = new ProcessArchivePackage($package->id);
        try {
            $job->handle($service);
            $this->fail('The missing receipt must remain an incident.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Required original document is missing:', $exception->getMessage());
            $job->failed($exception);
        }

        $this->artisan('archive:check', ['--organization' => $this->organization->id])->assertFailed();
        $this->assertSame($package->id, $service->request($this->organization, $this->year)->id);
        $this->assertDatabaseCount('archive_outbox', 1);
        $this->assertSame('failed', $package->refresh()->state);
        $this->assertNull($package->manifest_sha256);
        $this->assertDatabaseHas('archive_access_events', ['action' => 'control.daily', 'organization_id' => $this->organization->id]);

        match ($change) {
            'recovery' => Storage::disk('local')->put($path, 'recovered receipt'),
            'accounting' => Account::where('code', '1020')->update(['name' => 'Changed bank account']),
            'operator' => app(ArchiveAccessLog::class)->record($this->organization->id, $package->id, 'package.retry_requested'),
            'control' => app(ArchiveAccessLog::class)->record($this->organization->id, null, 'control.daily', metadata: [
                'issues' => ['Unprepared package: '.$package->id, 'An additional archive issue'],
            ]),
        };
        $next = $service->request($this->organization, $this->year);
        $this->assertSame(2, $next->version);
        $this->assertSame($originalHash, $package->refresh()->snapshot_sha256);
        $this->assertSame('failed', $package->state);
        $events = array_column($next->snapshot['archive_access_events'], 'action');
        $this->assertContains('package.failed', $events);
        $this->assertContains('control.daily', $events);
        if ($change === 'recovery') {
            $this->assertSame('prepared', $service->prepare($next)->state);
        }
    }

    public function test_retention_extension_does_not_change_partial_artifacts_during_resume(): void
    {
        $path = 'receipts/'.$this->organization->id.'/pending.pdf';
        Storage::disk('local')->put($path, 'original');
        Expense::factory()->for($this->organization)->create(['date' => '2026-09-01', 'receipt_path' => $path]);
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $baseline = $package->retention_until->toIso8601String();
        Storage::disk('local')->put($path, 'changed');
        try {
            $service->prepare($package);
            $this->fail('Changed original must interrupt preparation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('changed since capture', $exception->getMessage());
        }
        $policy = Storage::disk('local')->get($package->package_path.'/retention-policy.json');
        $package->update(['retention_until' => $package->retention_until->addYears(3), 'legal_hold' => true]);
        Storage::disk('local')->put($path, 'original');
        $service->prepare($package);
        $this->assertSame($policy, Storage::disk('local')->get($package->package_path.'/retention-policy.json'));
        $manifest = json_decode(Storage::disk('local')->get($package->package_path.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($baseline, $manifest['retention_until']);
        $this->assertSame('2040-12-31', $package->fresh()->retention_until->toDateString());
        $this->assertTrue($package->fresh()->legal_hold);
    }

    public function test_tampered_package_cannot_be_exported_or_reprepared(): void
    {
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $service->prepare($package);
        Storage::disk('local')->put($package->package_path.'/data/snapshot.json', '{}');
        $this->assertFalse($service->verify($package)['valid']);
        $this->expectException(\RuntimeException::class);
        $service->export($package);
    }

    public function test_request_and_outbox_are_atomic_and_cross_tenant_capture_is_rejected(): void
    {
        try {
            DB::transaction(function (): void {
                app(ArchivePackageService::class)->request($this->organization, $this->year);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseCount('archive_packages', 0);
        $this->assertDatabaseCount('archive_outbox', 0);
        $this->expectException(\InvalidArgumentException::class);
        app(ArchivePackageService::class)->request(Organization::factory()->create(), $this->year);
    }

    public function test_outbox_dispatch_and_resume_are_durable_and_idempotent(): void
    {
        Bus::fake();
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $this->artisan('archive:dispatch')->assertSuccessful();
        $this->artisan('archive:dispatch')->assertSuccessful();
        Bus::assertDispatchedTimes(ProcessArchivePackage::class, 1);
        (new ProcessArchivePackage($package->id))->handle($service);
        $this->assertNotNull(ArchiveOutbox::first()->completed_at);
        $service->retry($package);
        $this->assertNull(ArchiveOutbox::first()->completed_at);
        $this->assertSame('prepared', $package->fresh()->state);
    }

    public function test_exhausted_queue_dispatch_failures_become_visible_and_manual_retry_recovers(): void
    {
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        Bus::shouldReceive('dispatch')->times(3)->andThrow(new \RuntimeException('Queue unavailable'));
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->artisan('archive:dispatch')->assertFailed();
            $this->travel(41)->minutes();
        }
        $this->assertNull(ArchiveOutbox::firstOrFail()->dispatched_at);
        $this->artisan('archive:dispatch')->assertSuccessful();
        $this->assertSame('failed', $package->fresh()->state);
        $this->assertDatabaseHas('archive_access_events', ['archive_package_id' => $package->id, 'action' => 'package.dispatch_exhausted']);
        $service->retry($package);
        $this->assertSame(0, ArchiveOutbox::firstOrFail()->attempts);
        Bus::fake();
        $this->artisan('archive:dispatch')->assertSuccessful();
        Bus::assertDispatchedTimes(ProcessArchivePackage::class, 1);
        (new ProcessArchivePackage($package->id))->handle($service);
        $this->assertSame('prepared', $package->fresh()->state);
        $this->assertNotNull(ArchiveOutbox::firstOrFail()->completed_at);
    }

    public function test_salary_pdf_versions_without_a_fiscal_year_link_are_captured_for_their_period(): void
    {
        $employee = Employee::create([
            'organization_id' => $this->organization->id, 'first_name' => 'Archive', 'last_name' => 'Employee',
            'entry_date' => '2026-07-01', 'gross_salary' => '5000.00',
        ]);
        $slip = SalarySlip::create([
            'organization_id' => $this->organization->id, 'employee_id' => $employee->id,
            'period_month' => 9, 'period_year' => 2026, 'gross_salary' => '5000.00', 'net_salary' => '4500.00', 'deductions' => [],
        ]);
        foreach ([1, 2] as $version) {
            $bytes = '%PDF-1.7 salary original '.$version;
            $path = 'archives/issued/'.$this->organization->id.'/salary_slip_pdf/'.$slip->id.'/'.$version.'.pdf';
            Storage::disk('local')->put($path, $bytes);
            IssuedDocumentFile::create([
                'organization_id' => $this->organization->id, 'fiscal_year_id' => null,
                'document_type' => 'salary_slip_pdf', 'document_id' => $slip->id, 'version' => $version,
                'storage_path' => $path, 'checksum_sha256' => hash('sha256', $bytes), 'created_at' => now(),
            ]);
        }
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $this->assertCount(2, $package->snapshot['issued_document_files']);
        $service->prepare($package);
        $this->assertTrue($service->verify($package)['valid']);
        foreach ($package->snapshot['original_sources'] as $source) {
            $this->assertStringStartsWith('%PDF-1.7 salary original ', Storage::disk('local')->get($package->package_path.'/'.$source['package_path']));
        }
    }

    public function test_database_guards_reject_raw_snapshot_replacement_and_audit_deletion(): void
    {
        $package = app(ArchivePackageService::class)->request($this->organization, $this->year);
        try {
            DB::transaction(fn () => DB::table('archive_packages')->where('id', $package->id)->update(['snapshot' => '{}']));
            $this->fail('Raw evidence replacement must be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('cannot be replaced', $exception->getMessage());
        }
        $event = app(ArchiveAccessLog::class)->record($this->organization->id, $package->id, 'control.annual', metadata: ['valid' => true]);
        try {
            DB::transaction(fn () => DB::table('archive_access_events')->where('id', $event->id)->delete());
            $this->fail('Raw audit deletion must be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
        $this->expectException(\LogicException::class);
        $package->update(['retention_until' => now()]);
    }

    public function test_daily_capture_preserves_soft_deleted_organizations_without_restoring_them(): void
    {
        $this->travelTo($this->year->start_date->copy()->addDay());
        $this->organization->delete();

        $this->artisan('archive:capture', [
            '--organization' => $this->organization->id,
            '--fiscal-year' => $this->year->id,
        ])->assertSuccessful();

        $package = ArchivePackage::withoutGlobalScopes()->sole();
        $this->assertSame($this->organization->id, $package->organization_id);
        $this->assertSame($this->year->id, $package->fiscal_year_id);
        $this->assertSame('native', $package->provenance);
        $this->assertSame('pending', $package->state);
        $this->assertCount(2, $package->snapshot['transaction_lines']);
        $this->assertSame($package->id, ArchiveOutbox::query()->sole()->archive_package_id);
        $this->assertSoftDeleted($this->organization);
    }

    public function test_historical_backfill_records_honest_provenance_and_resumes(): void
    {
        $this->artisan('archive:backfill', ['--organization' => $this->organization->id, '--fiscal-year' => $this->year->id])->assertSuccessful();
        $this->artisan('archive:backfill', ['--organization' => $this->organization->id, '--fiscal-year' => $this->year->id])->assertSuccessful();
        $this->assertDatabaseCount('archive_packages', 1);
        $package = ArchivePackage::firstOrFail();
        $this->assertSame('historical_backfill', $package->provenance);
        app(ArchivePackageService::class)->prepare($package);
        $manifest = json_decode(Storage::disk('local')->get($package->package_path.'/manifest.json'), true);
        $this->assertFalse($manifest['historical_integrity_asserted']);
    }

    public function test_supporting_documents_are_preserved_before_the_first_daily_capture(): void
    {
        $path = 'receipts/'.$this->organization->id.'/original.txt';
        Storage::disk('local')->put($path, 'First receipt');
        $expense = Expense::factory()->for($this->organization)->create(['date' => '2026-09-01', 'receipt_path' => $path]);
        $replacement = 'receipts/'.$this->organization->id.'/replacement.txt';
        Storage::disk('local')->put($replacement, 'Second receipt');
        $expense->update(['receipt_path' => $replacement]);
        app(OrganizationDocumentStorageService::class)->delete($this->organization, $path);
        Storage::disk('local')->assertMissing($path);
        $versions = IssuedDocumentFile::query()->where('document_type', 'supporting_expense')->orderBy('version')->get();
        $this->assertCount(2, $versions);
        $this->assertSame('First receipt', Storage::disk('local')->get($versions[0]->storage_path));
        $package = app(ArchivePackageService::class)->request($this->organization, $this->year);
        app(ArchivePackageService::class)->prepare($package);
        $sources = collect($package->snapshot['original_sources'])->where('type', 'issued_document');
        $this->assertCount(2, $sources);
        $this->assertTrue(app(ArchivePackageService::class)->verify($package)['valid']);
    }

    public function test_posted_entries_and_lines_are_immutable_even_through_raw_queries(): void
    {
        $entry = JournalEntry::where('reference', 'OPEN')->firstOrFail();
        $line = $entry->lines()->firstOrFail();
        foreach ([
            fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['description' => 'tampered']),
            fn () => DB::table('journal_entries')->where('id', $entry->id)->delete(),
            fn () => DB::table('transaction_lines')->where('id', $line->id)->update(['debit' => '999']),
            fn () => DB::table('transaction_lines')->where('id', $line->id)->delete(),
            fn () => DB::table('transaction_lines')->insert(['journal_entry_id' => $entry->id, 'account_id' => $line->account_id, 'debit' => '1', 'credit' => '0']),
        ] as $mutation) {
            try {
                DB::transaction($mutation);
                $this->fail('Posted accounting evidence cannot be replaced.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Posted journal', $exception->getMessage());
            }
        }
        $this->assertSame('1234.56', $line->fresh()->debit);
    }

    public function test_initial_posted_classification_appends_protected_audit_evidence(): void
    {
        $entry = JournalEntry::where('reference', 'OPEN')->firstOrFail();
        DB::table('journal_entries')->where('id', $entry->id)->update(['type' => 'year_end_closing']);
        $event = DB::table('archive_access_events')->where('action', 'ledger.classification_changed')->first();
        $this->assertNotNull($event);
        $metadata = json_decode($event->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($entry->id, $metadata['entry_id']);
        $this->assertNull($metadata['previous_type']);
        $this->assertSame('year_end_closing', $metadata['new_type']);
        $this->assertSame($this->organization->id, $event->organization_id);
    }

    public function test_archived_entry_classification_cannot_be_changed_even_from_null(): void
    {
        $entry = JournalEntry::where('reference', 'OPEN')->firstOrFail();
        $entry->update(['archived_at' => now()]);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Posted journal entries require a correcting entry');
        DB::transaction(fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['type' => 'year_end_closing']));
    }

    public function test_matching_metadata_changes_preserve_financial_fields_and_append_evidence(): void
    {
        $line = JournalEntry::where('reference', 'OPEN')->firstOrFail()->lines()->firstOrFail();
        DB::table('transaction_lines')->where('id', $line->id)->update(['lettrage_key' => 'A']);
        $this->assertSame('1234.56', $line->fresh()->debit);
        $event = DB::table('archive_access_events')->where('action', 'ledger.matching_changed')->first();
        $this->assertNotNull($event);
        $metadata = json_decode($event->metadata, true);
        $this->assertNull($metadata['previous_key']);
        $this->assertSame('A', $metadata['new_key']);
        $package = app(ArchivePackageService::class)->request($this->organization, $this->year);
        $this->assertSame('ledger.matching_changed', $package->snapshot['archive_access_events'][0]['action']);
    }

    public function test_intermediate_files_are_removed_before_the_prepared_state_is_committed(): void
    {
        $service = app(ArchivePackageService::class);
        $package = $service->request($this->organization, $this->year);
        $temporary = $package->package_path.'/working/interrupted.pdf';
        Storage::disk('local')->put($temporary, 'Incomplete work from an interrupted attempt');
        $observed = false;
        Event::listen('eloquent.updating: '.ArchivePackage::class, function (ArchivePackage $updating) use ($package, $temporary, &$observed): void {
            if ($updating->id === $package->id && $updating->state === 'prepared') {
                $this->assertFalse(Storage::disk('local')->exists($temporary));
                $observed = true;
            }
        });
        $service->prepare($package);
        $this->assertTrue($observed);
        $this->assertTrue($service->verify($package)['valid']);
    }
}
