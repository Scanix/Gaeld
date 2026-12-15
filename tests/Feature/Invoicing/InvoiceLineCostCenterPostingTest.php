<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\DTOs\JournalEntryData;
use App\Domains\Accounting\DTOs\JournalLineData;
use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Exceptions\DuplicateReferenceException;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Accounting\Services\LedgerService;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\CreateCreditNoteAction;
use App\Domains\Invoicing\Actions\CreateInvoiceAction;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\DTOs\CreateInvoiceData;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\InvalidInvoiceStateException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class InvoiceLineCostCenterPostingTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private CostCenter $a;

    private CostCenter $b;

    private Contact $customer;

    private VatRate $standard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 8, 20));
        $this->setUpOrganization();
        config(['features.analytical' => true]);
        foreach (['1100' => AccountType::Asset, '3000' => AccountType::Revenue, '2200' => AccountType::Liability] as $code => $type) {
            Account::create(['code' => (string) $code, 'name' => 'Account '.$code, 'type' => $type]);
        }
        $this->a = CostCenter::create(['code' => 'A', 'name' => 'Members']);
        $this->b = CostCenter::create(['code' => 'B', 'name' => 'Visitors']);
        $this->customer = Contact::factory()->for($this->org)->create(['default_cost_center_id' => $this->a->id]);
        $this->standard = VatRate::create(['code' => 'NORMAL', 'name' => 'Standard', 'rate' => '8.10']);
    }

    /** @param list<array<string,mixed>> $lines */
    private function draft(array $lines, string $currency = 'CHF'): Invoice
    {
        return app(CreateInvoiceAction::class)->execute(CreateInvoiceData::fromArray([
            'organization_id' => $this->org->id, 'customer_id' => $this->customer->id, 'number' => 'INV-1',
            'issue_date' => '2026-08-01', 'due_date' => '2026-08-31', 'currency' => $currency, 'lines' => $lines,
        ]));
    }

    /** @return list<array{string, string|null, string, string}> */
    private function rows(Invoice $document): array
    {
        $journal = $document->journalEntry;
        $this->assertTrue($journal->isBalanced());
        $rows = $journal->lines->load('account')->map(fn ($line) => [
            $line->account->code, $line->cost_center_id, $line->debit, $line->credit,
        ])->all();
        sort($rows);

        return $rows;
    }

    public function test_mixed_centers_split_only_revenue_and_credits_reverse_issued_amounts_and_allocations(): void
    {
        $reduced = VatRate::create(['code' => 'RED', 'name' => 'Reduced', 'rate' => '2.60']);
        $a = (string) $this->a->id;
        $b = (string) $this->b->id;
        $base = ['quantity' => 1, 'vat_rate_id' => $this->standard->id];
        $invoice = $this->draft([
            $base + ['description' => 'Member', 'unit_price' => 500, 'discount_percent' => 20],
            $base + ['description' => 'Visitor', 'unit_price' => 150, 'cost_center_id' => $b],
            $base + ['description' => 'Rebate', 'type' => 'discount', 'discount_type' => 'flat', 'unit_price' => 50, 'cost_center_id' => $b],
            ['description' => 'Books', 'quantity' => 2, 'unit_price' => 100, 'vat_rate_id' => $reduced->id, 'cost_center_id' => $b],
            ['type' => 'text', 'description' => 'Thank you', 'quantity' => 0, 'unit_price' => 0],
        ]);
        $finalize = app(FinalizeInvoiceAction::class);
        $issued = $finalize->execute($invoice);
        $expected = [
            ['1100', null, '745.70', '0.00'], ['2200', null, '0.00', '40.50'], ['2200', null, '0.00', '5.20'],
            ['3000', $a, '0.00', '400.00'], ['3000', $b, '0.00', '100.00'], ['3000', $b, '0.00', '200.00'],
        ];
        sort($expected);
        $this->assertSame($expected, $this->rows($issued));
        $snapshot = [$this->a->id, $this->b->id, $this->b->id, $this->b->id, null];
        $this->assertSame($snapshot, $issued->lines->pluck('issued_cost_center_id')->all());
        $entries = VatEntry::where('journal_entry_id', $issued->journal_entry_id)->get()->keyBy('vat_rate_id');
        $this->assertCount(2, $entries);
        $this->assertSame('500.00', $entries[$this->standard->id]->base_amount);
        $this->assertSame('200.00', $entries[$reduced->id]->base_amount);

        $this->customer->update(['default_cost_center_id' => $this->b->id]);
        $this->standard->update(['rate' => 10]);
        $this->b->update(['is_active' => false]);
        config(['features.analytical' => false]);
        $credit = app(CreateCreditNoteAction::class)->execute($issued);
        $this->assertSame($snapshot, $credit->lines->pluck('issued_cost_center_id')->all());
        $credited = $finalize->execute($credit);
        $this->assertSame($snapshot, $credited->lines->pluck('issued_cost_center_id')->all());
        $reversed = array_map(fn ($row) => [$row[0], $row[1], $row[3], $row[2]], $expected);
        sort($reversed);
        $this->assertSame($reversed, $this->rows($credited));
        $vat = VatEntry::where('journal_entry_id', $credited->journal_entry_id)->get()->keyBy('vat_rate_id');
        $this->assertCount(2, $vat);
        foreach ($entries as $id => $entry) {
            $this->assertSame('0.00', bcadd($entry->base_amount, $vat[$id]->base_amount, 2));
            $this->assertSame('0.00', bcadd($entry->vat_amount, $vat[$id]->vat_amount, 2));
        }
    }

    public function test_fx_splits_conserve_the_rounded_vat_base_and_a_null_share_stays_unassigned_on_credit(): void
    {
        $this->customer->update(['default_cost_center_id' => null]);
        ExchangeRate::create(['currency_from' => 'EUR', 'currency_to' => 'CHF', 'rate' => '1.005', 'date' => '2026-08-01', 'source' => 'manual']);
        $base = ['quantity' => 1, 'unit_price' => 1, 'vat_rate_id' => $this->standard->id];
        $finalize = app(FinalizeInvoiceAction::class);
        $invoice = $finalize->execute($this->draft([
            $base + ['description' => 'First', 'cost_center_id' => $this->b->id],
            $base + ['description' => 'Second'],
        ], 'EUR'));
        $rows = $this->rows($invoice);
        $this->assertSame(['1100', null, '2.17', '0.00'], $rows[0]);
        $this->assertSame(['2200', null, '0.00', '0.16'], $rows[1]);
        $this->assertSame('2.01', VatEntry::where('journal_entry_id', $invoice->journal_entry_id)->sole()->base_amount);
        $this->assertSame('2.01', bcadd($rows[2][3], $rows[3][3], 2));
        $this->customer->update(['default_cost_center_id' => $this->a->id]);
        $credit = $finalize->execute(app(CreateCreditNoteAction::class)->execute($invoice));
        $this->assertSame([$this->b->id, null], $credit->lines->pluck('issued_cost_center_id')->all());
        $this->assertSame(array_map(fn ($row) => [$row[0], $row[1], $row[3], $row[2]], $rows), $this->rows($credit));
    }

    private function legacyPosting(): string
    {
        return app(LedgerService::class)->postEntry($this->org->id, new JournalEntryData(
            date: '2026-08-01', reference: 'INV-1', description: 'Earlier posting',
            lines: [
                new JournalLineData(accountId: (string) Account::where('code', '1100')->sole()->id, debit: '50.00', credit: '0'),
                new JournalLineData(accountId: (string) Account::where('code', '3000')->sole()->id, debit: '0', credit: '50.00', costCenterId: (string) $this->b->id),
            ],
        ))->id;
    }

    public function test_an_old_invoice_uses_its_single_ledger_allocation_or_remains_unassigned_if_no_posting_exists(): void
    {
        $posting = $this->legacyPosting();
        $this->b->update(['is_active' => false]);
        foreach ([$posting, null] as $id) {
            $legacy = Invoice::factory()->sent()->for($this->org)->for($this->customer, 'customer')->create([
                'subtotal' => '50.00', 'total' => '50.00', 'journal_entry_id' => $id,
            ]);
            $legacy->lines()->create(['type' => 'item', 'description' => 'Legacy', 'quantity' => 1, 'unit_price' => 50, 'amount' => '50.00']);
            $credit = app(FinalizeInvoiceAction::class)->execute(app(CreateCreditNoteAction::class)->execute($legacy));
            $this->assertSame($id === null ? null : $this->b->id, $credit->lines->sole()->issued_cost_center_id);
            $this->assertSame(['3000', $id === null ? null : (string) $this->b->id, '50.00', '0.00'], $this->rows($credit)[1]);
            $this->assertNull($legacy->lines()->sole()->issued_cost_center_id);
        }
    }

    public function test_a_failed_ledger_write_rolls_back_the_issued_snapshot_with_the_invoice(): void
    {
        $this->legacyPosting();
        $invoice = $this->draft([['description' => 'Duplicate', 'quantity' => 1, 'unit_price' => 10, 'cost_center_id' => $this->b->id]]);
        try {
            app(FinalizeInvoiceAction::class)->execute($invoice);
            $this->fail('The existing journal reference must block the posting.');
        } catch (DuplicateReferenceException) {
            $this->assertSame(InvoiceStatus::Draft, $invoice->refresh()->status);
            $this->assertNull($invoice->lines()->sole()->issued_cost_center_id);
            $this->assertSame($this->b->id, $invoice->lines()->sole()->cost_center_id);
            $this->assertDatabaseCount('journal_entries', 1);
        }
    }

    public static function unavailable(): array
    {
        return [['foreign'], ['inactive'], ['disabled']];
    }

    #[DataProvider('unavailable')]
    public function test_unavailable_override_cannot_fall_back_to_the_contact_when_posting(string $reason): void
    {
        $invoice = $this->draft([['description' => 'Sale', 'quantity' => 1, 'unit_price' => 10, 'cost_center_id' => $this->b->id]]);
        if ($reason === 'disabled') {
            config(['features.analytical' => false]);
        } elseif ($reason === 'inactive') {
            $this->b->update(['is_active' => false]);
        } else {
            $other = CostCenter::create(['organization_id' => Organization::factory()->create()->id, 'code' => 'B', 'name' => 'Other']);
            $invoice->lines()->update(['cost_center_id' => $other->id]);
        }
        try {
            app(FinalizeInvoiceAction::class)->execute($invoice);
            $this->fail('An invalid explicit assignment cannot be silently replaced.');
        } catch (InvalidInvoiceStateException) {
            $this->assertSame(InvoiceStatus::Draft, $invoice->refresh()->status);
            $this->assertNull($invoice->lines()->sole()->issued_cost_center_id);
            $this->assertDatabaseCount('journal_entries', 0);
        }
    }
}
