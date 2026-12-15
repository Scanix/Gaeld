<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\VatEntry;
use App\Domains\Accounting\Models\VatRate;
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
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

final class InvoiceCostCenterTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 8, 20));
        $this->setUpOrganization();
        config(['features.analytical' => true]);
        foreach (['1100' => AccountType::Asset, '3000' => AccountType::Revenue, '2200' => AccountType::Liability] as $code => $type) {
            Account::create(['organization_id' => $this->org->id, 'code' => (string) $code, 'name' => 'Fixture '.$code, 'type' => $type]);
        }
    }

    private function assign(Contact $customer, CostCenter $center): void
    {
        $name = $customer->name.' '.$center->code;
        $this->actAsOrg()->put('/contacts/'.$customer->uuid, [
            'name' => $name,
            'default_cost_center_id' => $center->id,
        ])->assertSessionHasNoErrors()->assertRedirect('/contacts/'.$customer->uuid);
        $this->assertSame($name, $customer->refresh()->name);
        $this->assertSame($center->id, $customer->default_cost_center_id);
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(Contact $customer, string $number, array $lines): Invoice
    {
        return app(CreateInvoiceAction::class)->execute(CreateInvoiceData::fromArray([
            'organization_id' => $this->org->id, 'customer_id' => $customer->id, 'number' => $number,
            'issue_date' => '2026-08-01', 'due_date' => '2026-08-31', 'currency' => 'CHF', 'lines' => $lines,
        ]));
    }

    /** @return array<string, string> */
    private function totals(CostCenter $a, CostCenter $b): array
    {
        $totals = [];
        foreach (['all' => null, 'A' => $a->id, 'B' => $b->id] as $scope => $id) {
            $query = http_build_query(['from' => '2026-01-01', 'to' => '2026-12-31', 'cost_center_id' => $id]);
            $page = $this->actAsOrg()->get('/accounting/analytical-report?'.$query)->assertOk()->viewData('page');
            $totals[$scope] = number_format($page['props']['report']['total_revenue'], 2, '.', '');
        }

        return $totals;
    }

    /**
     * @param  list<array{string,string,string}>  $amounts
     * @return list<string|null>
     */
    private function posting(Invoice $doc, array $amounts): array
    {
        $doc->load('journalEntry.lines.account');
        $this->assertTrue($doc->journalEntry->isBalanced());
        $observed = [];
        $centres = [];
        foreach ($doc->journalEntry->lines as $line) {
            $code = $line->account->code;
            $observed[] = [$code, $line->debit, $line->credit];
            if ($code === '3000') {
                $centres[] = $line->cost_center_id;
            } else {
                $this->assertNull($line->cost_center_id, 'VAT and receivables must remain unallocated.');
            }
        }
        sort($amounts);
        sort($observed);
        $this->assertSame($amounts, $observed);

        return $centres;
    }

    public function test_revenue_uses_the_default_at_posting_and_credit_reverses_the_original_allocation_and_vat(): void
    {
        $org = ['organization_id' => $this->org->id];
        $a = CostCenter::create($org + ['code' => 'A', 'name' => 'Members', 'is_active' => true]);
        $b = CostCenter::create($org + ['code' => 'B', 'name' => 'Visitors', 'is_active' => true]);
        $standard = VatRate::create($org + ['code' => 'NORMAL', 'name' => 'Standard', 'rate' => '8.10']);
        $reduced = VatRate::create($org + ['code' => 'REDUCED', 'name' => 'Reduced', 'rate' => '2.60']);
        $first = Contact::create($org + ['name' => 'Synthetic A']);
        $second = Contact::create($org + ['name' => 'Synthetic B']);
        $invoice = $this->draft($first, 'INV-229-A', [
            ['description' => 'Work', 'quantity' => 1, 'unit_price' => 500, 'discount_percent' => 20, 'vat_rate_id' => $standard->id],
            ['description' => 'Book', 'quantity' => 2, 'unit_price' => 50, 'vat_rate_id' => $reduced->id],
        ]);
        // Assignment after drafting checks resolution at posting, without editing invoice lines.
        $this->assign($first, $a);
        $this->assign($second, $b);
        $finalize = app(FinalizeInvoiceAction::class);
        $invoice = $finalize->execute($invoice->refresh());
        $other = $finalize->execute($this->draft($second, 'INV-229-B', [
            ['description' => 'Visit', 'quantity' => 1, 'unit_price' => 200, 'vat_rate_id' => $standard->id],
        ]));
        $original = $this->posting($invoice, [
            ['1100', '535.00', '0.00'], ['3000', '0.00', '400.00'], ['3000', '0.00', '100.00'],
            ['2200', '0.00', '32.40'], ['2200', '0.00', '2.60'],
        ]);
        $otherCentres = $this->posting($other, [
            ['1100', '216.20', '0.00'], ['3000', '0.00', '200.00'], ['2200', '0.00', '16.20'],
        ]);
        $this->assertSame([(string) $a->id, (string) $a->id], $original);
        $this->assertSame([(string) $b->id], $otherCentres);
        $this->assertSame(['all' => '700.00', 'A' => '500.00', 'B' => '200.00'], $this->totals($a, $b));
        $this->assign($first, $b);
        $a->update(['is_active' => false]);
        $standard->update(['rate' => 9]);
        $this->travelTo(now()->setDate(2026, 8, 20));
        $credit = $finalize->execute(app(CreateCreditNoteAction::class)->execute($invoice->refresh()));
        $this->assertSame($invoice->id, $credit->related_invoice_id);
        $this->assertSame('2026-08-20', $credit->issue_date->toDateString());
        $credited = $this->posting($credit, [
            ['1100', '0.00', '535.00'], ['3000', '400.00', '0.00'], ['3000', '100.00', '0.00'],
            ['2200', '32.40', '0.00'], ['2200', '2.60', '0.00'],
        ]);
        $output = VatEntry::where('journal_entry_id', $invoice->journal_entry_id)->get()->keyBy('vat_rate_id');
        $reversal = VatEntry::where('journal_entry_id', $credit->journal_entry_id)->get()->keyBy('vat_rate_id');
        $this->assertCount(2, $output);
        $this->assertCount(2, $reversal);
        $this->assertSame('32.40', $output[$standard->id]->vat_amount);
        $this->assertSame('2.60', $output[$reduced->id]->vat_amount);
        foreach ($output as $rate => $entry) {
            $this->assertSame('0.00', bcadd($entry->vat_amount, $reversal[$rate]->vat_amount, 2));
            $this->assertSame('0.00', bcadd($entry->base_amount, $reversal[$rate]->base_amount, 2));
        }
        $this->assertSame($original, $credited);
        $this->assertSame(['all' => '200.00', 'A' => '0.00', 'B' => '200.00'], $this->totals($a, $b));
    }

    public function test_credit_for_unassigned_invoice_does_not_inherit_a_later_default(): void
    {
        $org = ['organization_id' => $this->org->id];
        $customer = Contact::factory()->for($this->org)->create();
        $center = CostCenter::create($org + ['code' => 'NEW', 'name' => 'New centre', 'is_active' => true]);
        $finalize = app(FinalizeInvoiceAction::class);
        $invoice = $finalize->execute($this->draft($customer, 'INV-229-HIST', [
            ['description' => 'Historical fee', 'quantity' => 1, 'unit_price' => 60],
        ]));
        $this->assertSame([null], $this->posting($invoice, [
            ['1100', '60.00', '0.00'], ['3000', '0.00', '60.00'],
        ]));
        $this->assign($customer, $center);
        $credit = $finalize->execute(app(CreateCreditNoteAction::class)->execute($invoice->refresh()));
        $this->assertSame([null], $this->posting($credit, [
            ['1100', '0.00', '60.00'], ['3000', '60.00', '0.00'],
        ]));
    }

    public function test_new_postings_skip_inactive_foreign_or_disabled_defaults_but_credits_keep_the_issued_value(): void
    {
        $center = CostCenter::create(['organization_id' => $this->org->id, 'code' => 'A', 'name' => 'Original']);
        $customer = Contact::factory()->for($this->org)->create(['default_cost_center_id' => $center->id]);
        $finalize = app(FinalizeInvoiceAction::class);
        $line = [['description' => 'Membership', 'quantity' => 1, 'unit_price' => 50]];
        $invoice = $finalize->execute($this->draft($customer, 'ACTIVE', $line));
        config(['features.analytical' => false]);
        $credit = $finalize->execute(app(CreateCreditNoteAction::class)->execute($invoice));
        $this->assertSame([(string) $center->id], $this->posting($credit, [
            ['1100', '0.00', '50.00'], ['3000', '50.00', '0.00'],
        ]));
        $expected = [['1100', '50.00', '0.00'], ['3000', '0.00', '50.00']];
        $this->assertSame([null], $this->posting($finalize->execute($this->draft($customer, 'DISABLED', $line)), $expected));
        config(['features.analytical' => true]);
        $center->update(['is_active' => false]);
        $this->assertSame([null], $this->posting($finalize->execute($this->draft($customer, 'INACTIVE', $line)), $expected));
        $foreign = CostCenter::create(['organization_id' => Organization::factory()->create()->id, 'code' => 'B', 'name' => 'Other']);
        $customer->update(['default_cost_center_id' => $foreign->id]);
        $this->assertSame([null], $this->posting($finalize->execute($this->draft($customer, 'FOREIGN', $line)), $expected));
    }

    public function test_a_linked_credit_cannot_take_an_unrelated_organizations_allocation_or_fall_back_to_the_customer(): void
    {
        $center = CostCenter::create(['organization_id' => $this->org->id, 'code' => 'A', 'name' => 'Members']);
        $customer = Contact::factory()->for($this->org)->create(['default_cost_center_id' => $center->id]);
        $finalize = app(FinalizeInvoiceAction::class);
        $invoice = $finalize->execute($this->draft($customer, 'ISSUED', [
            ['description' => 'Membership', 'quantity' => 1, 'unit_price' => 50],
        ]));
        $credit = app(CreateCreditNoteAction::class)->execute($invoice);
        $foreign = Invoice::factory()->for(Organization::factory()->create())->create(['customer_id' => null]);
        $credit->update(['related_invoice_id' => $foreign->id]);

        try {
            $finalize->execute($credit);
            $this->fail('A linked credit must have an original posting within its organization.');
        } catch (InvalidInvoiceStateException) {
            $this->assertSame(InvoiceStatus::Draft, $credit->refresh()->status);
            $this->assertNull($credit->journal_entry_id);
            $this->assertDatabaseCount('journal_entries', 1);
        }
    }
}
