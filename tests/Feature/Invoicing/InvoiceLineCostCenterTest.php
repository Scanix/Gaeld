<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class InvoiceLineCostCenterTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private CostCenter $center;

    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        config(['features.analytical' => true]);
        $this->center = CostCenter::create(['code' => 'MEM', 'name' => 'Members']);
        $this->customer = Contact::create(['name' => 'Customer']);
    }

    public function test_web_draft_displays_replaces_and_clears_line_overrides(): void
    {
        $this->actAsOrg()->get(route('invoices.create'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('costCenters.0.code', 'MEM'));
        $invoice = $this->draft();
        foreach (['invoices.show', 'invoices.edit'] as $route) {
            $this->actAsOrg()->get(route($route, $invoice))->assertOk()->assertInertia(fn ($page) => $page
                ->where('invoice.lines.0.cost_center_id', $this->center->id)
                ->where('invoice.lines.0.cost_center.name', 'Members')
                ->missing('invoice.lines.0.issued_cost_center_id'));
        }

        $payload = $this->payload() + ['number' => $invoice->number];
        $payload['lines'][0]['id'] = $invoice->lines()->sole()->id;
        $this->center->update(['is_active' => false]);
        $this->actAsOrg()->get(route('invoices.edit', $invoice))->assertInertia(fn ($page) => $page
            ->has('costCenters', 0)->where('invoice.lines.0.cost_center.name', 'Members'));
        $this->actAsOrg()->put(route('invoices.update', $invoice), $payload)->assertSessionHas('success');
        $line = $invoice->lines()->sole();
        $this->assertSame($this->center->id, $line->cost_center_id);
        $payload['lines'][0]['id'] = $line->id;
        $payload['lines'][0]['cost_center_id'] = null;
        $this->actAsOrg()->put(route('invoices.update', $invoice), $payload)->assertSessionHas('success');
        $this->assertNull($invoice->lines()->sole()->cost_center_id);
        $this->actAsOrg()->post(route('invoices.store'), $this->payload())->assertSessionHasErrors('lines.0.cost_center_id');
    }

    public function test_only_monetary_lines_accept_overrides_and_duplicate_only_copies_active_ones(): void
    {
        $payload = $this->payload();
        $payload['lines'][0]['type'] = 'text';
        $this->actAsOrg()->post(route('invoices.store'), $payload)->assertSessionHasErrors('lines.0.cost_center_id');
        $discount = CostCenter::create(['code' => 'DISC', 'name' => 'Discounts']);
        $payload = $this->payload();
        $payload['lines'][] = ['type' => 'discount', 'discount_type' => 'flat', 'description' => 'Discount', 'quantity' => 1, 'unit_price' => '5', 'cost_center_id' => $discount->id];
        $this->actAsOrg()->post(route('invoices.store'), $payload)->assertSessionHas('success');
        $invoice = Invoice::query()->sole();
        $this->assertSame([$this->center->id, $discount->id], $invoice->lines()->pluck('cost_center_id')->all());

        $discount->update(['is_active' => false]);
        $this->actAsOrg()->post(route('invoices.duplicate', $invoice))->assertSessionHas('success');
        $copy = Invoice::query()->whereKeyNot($invoice->id)->sole();
        $this->assertSame([$this->center->id, null], $copy->lines()->pluck('cost_center_id')->all());
        $this->assertFalse($copy->lines()->whereNotNull('issued_cost_center_id')->exists());
    }

    public function test_invoice_only_user_can_edit_the_description_without_reading_or_changing_the_hidden_assignment(): void
    {
        $invoice = $this->draft();
        $this->user->syncRoles([]);
        $this->user->givePermissionTo(Permission::InvoicingView, Permission::InvoicingEdit, Permission::InvoicingCreate);
        foreach (['invoices.show', 'invoices.edit'] as $route) {
            $this->actAsOrg()->get(route($route, $invoice))->assertOk()->assertInertia(fn ($page) => $page
                ->missing('costCenters')->missing('invoice.lines.0.cost_center_id')
                ->missing('invoice.lines.0.cost_center')->missing('invoice.lines.0.issued_cost_center_id'));
        }

        $payload = $this->payload() + ['number' => $invoice->number];
        $payload['lines'][0]['id'] = $invoice->lines()->sole()->id;
        $payload['lines'][0]['cost_center_id'] = null;
        $url = route('invoices.update', $invoice);
        $this->actAsOrg()->put($url, $payload)->assertSessionHasErrors('lines.0.cost_center_id');
        unset($payload['lines'][0]['cost_center_id']);
        $payload['lines'][0]['description'] = 'Revised';
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $this->assertSame($this->center->id, $invoice->lines()->sole()->cost_center_id);
        $this->actAsOrg()->post(route('invoices.duplicate', $invoice))->assertSessionHas('success');
        $copy = Invoice::query()->whereKeyNot($invoice->id)->sole();
        $this->assertNull($copy->lines()->sole()->cost_center_id);
    }

    public function test_linked_credit_preserves_mixed_allocations_and_null_after_reordering_and_rejects_ambiguous_replacement(): void
    {
        $original = $this->draft();
        $credit = Invoice::factory()->create([
            'organization_id' => $this->org->id, 'customer_id' => $this->customer->id, 'status' => 'draft',
            'type' => InvoiceType::CreditNote, 'related_invoice_id' => $original->id,
        ]);
        $payload = $this->payload() + ['number' => $credit->number];
        $payload['lines'] = [];
        foreach ([$this->center->id, null] as $index => $centerId) {
            $fields = ['type' => 'item', 'description' => 'Credit '.$index, 'quantity' => 1, 'unit_price' => '-100.00'];
            $line = $credit->lines()->make($fields + ['amount' => '-100.00', 'sort_order' => $index]);
            $line->forceFill(['issued_cost_center_id' => $centerId])->save();
            $payload['lines'][] = $fields + ['id' => $line->id];
        }
        $this->actAsOrg()->get(route('invoices.edit', $credit))->assertInertia(fn ($page) => $page->missing('costCenters'));
        $url = route('invoices.update', $credit);
        $invalid = $payload;
        $invalid['lines'][0]['cost_center_id'] = $this->center->id;
        $this->actAsOrg()->put($url, $invalid)->assertSessionHasErrors('lines.0.cost_center_id');
        unset($invalid['lines'][0]['id'], $invalid['lines'][0]['cost_center_id']);
        $this->actAsOrg()->put($url, $invalid)->assertSessionHasErrors('lines.0.cost_center_id');

        $payload['lines'] = array_reverse($payload['lines']);
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $this->assertSame([null, $this->center->id], $credit->lines()->pluck('issued_cost_center_id')->all());
    }

    private function draft(): Invoice
    {
        $this->actAsOrg()->post(route('invoices.store'), $this->payload())->assertSessionHas('success');

        return Invoice::query()->sole();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'customer_id' => $this->customer->id, 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31',
            'lines' => [['type' => 'item', 'description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00', 'cost_center_id' => $this->center->id]],
        ];
    }
}
