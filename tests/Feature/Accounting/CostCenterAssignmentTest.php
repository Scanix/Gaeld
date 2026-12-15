<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Support\Contracts\FeatureResolver;
use App\Support\FeatureFlag;
use Illuminate\Support\Facades\Validator;
use Inertia\Testing\AssertableInertia;
use Tests\Security\SecurityTestCase;

class CostCenterAssignmentTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.analytical' => true]);
        app(CurrentOrganization::class)->set($this->orgA);
        $this->actingAs($this->ownerA)->withSession(['current_organization_id' => $this->orgA->id]);
    }

    public function test_new_assignments_require_analytics_and_an_active_centre_inside_the_bound_tenant(): void
    {
        $center = CostCenter::create(['code' => 'A', 'name' => 'Members']);
        $other = CostCenter::create(['organization_id' => $this->orgB->id, 'code' => 'B', 'name' => 'Other']);
        $old = CostCenter::create(['code' => 'OLD', 'name' => 'Inactive', 'is_active' => false]);
        $id = $this->orgA->id;
        $valid = fn (mixed $value): bool => Validator::make(['id' => $value], ['id' => CostCenterAssignment::rules($id)])->passes();

        $this->assertCount(1, CostCenterAssignment::options($id));
        $this->assertSame([], CostCenterAssignment::options($this->orgB->id));
        $this->assertSame((string) $center->id, CostCenterAssignment::active($id, $center->id));
        $this->assertNull(CostCenterAssignment::active($id, $old->id));
        $this->assertNull(CostCenterAssignment::active($id, $other->id));
        foreach ([$center->id, (string) $center->id, null] as $value) {
            $this->assertTrue($valid($value));
        }
        foreach ([$old->id, $other->id, true, false, '1x', '+1', '0', -1, [$center->id], '9999999999999999999999999'] as $value) {
            $this->assertFalse($valid($value));
        }

        $this->orgA->forceFill(['enabled_modules' => ['analytical' => false]]);
        $this->assertFalse($valid($center->id));
        $this->assertTrue($valid(null));
        $this->assertNull(CostCenterAssignment::active($id, $center->id));
        $this->assertSame([], CostCenterAssignment::options($id));
    }

    public function test_an_entitlement_cannot_override_an_owner_disabling_analytical_accounting(): void
    {
        CostCenter::create(['code' => 'A', 'name' => 'Members']);
        $resolver = $this->createStub(FeatureResolver::class);
        $resolver->method('enabled')->willReturn(true);
        $resolver->method('enabledForOrg')->willReturn(true);
        $this->app->instance(FeatureResolver::class, $resolver);
        $this->orgA->update(['enabled_modules' => ['analytical' => false]]);

        $this->assertFalse(FeatureFlag::enabledForOrg('analytical', $this->orgA));
        $this->assertFalse(CostCenterAssignment::enabled($this->orgA->id));
        $this->assertTrue(FeatureFlag::enabledForOrg('analytical', $this->orgB));
        $this->assertTrue(FeatureFlag::enabledForOrg('multi_currency', $this->orgA));
        $this->assertSame([], CostCenterAssignment::options($this->orgA->id));

        $denied = $this->createStub(FeatureResolver::class);
        $denied->method('enabled')->willReturn(true);
        $denied->method('enabledForOrg')->willReturn(false);
        $this->app->instance(FeatureResolver::class, $denied);
        $this->orgA->update(['enabled_modules' => ['analytical' => true]]);
        $this->assertFalse(FeatureFlag::enabledForOrg('analytical', $this->orgA));
    }

    public function test_reports_retain_inactive_filters_and_do_not_fall_back_to_unfiltered_data(): void
    {
        $other = CostCenter::create(['organization_id' => $this->orgB->id, 'code' => 'B', 'name' => 'Other']);
        $old = CostCenter::create(['code' => 'OLD', 'name' => 'Inactive', 'is_active' => false]);
        $this->get('/accounting/analytical-report?cost_center_id='.$old->id)
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('costCenters', 1)->where('costCenters.0.is_active', false)
            ->where('filters.cost_center_id', (string) $old->id));

        foreach (['', '/export/csv', '/export/pdf'] as $suffix) {
            $path = '/accounting/analytical-report'.$suffix;
            $this->getJson($path.'?cost_center_id='.$other->id)->assertNotFound();
            $this->getJson($path.'?cost_center_id=0')->assertUnprocessable();
            $this->getJson($path.'?cost_center_id[]=1')->assertUnprocessable();
            $this->getJson($path.'?from=2026-01-02&to=2026-01-01')->assertUnprocessable();
        }
    }

    public function test_referenced_centres_cannot_be_deleted_even_after_archiving_the_invoice(): void
    {
        $invoice = Invoice::factory()->for($this->orgA)->create(['customer_id' => null]);
        $assignment = CostCenter::create(['code' => 'USE', 'name' => 'Services']);
        $issued = CostCenter::create(['code' => 'OLD', 'name' => 'Issued']);
        $line = $invoice->lines()->create([
            'description' => 'Service', 'quantity' => 1, 'unit_price' => 50, 'amount' => 50,
            'cost_center_id' => $assignment->id,
        ]);
        $line->forceFill(['issued_cost_center_id' => $issued->id])->save();
        $invoice->delete();
        foreach ([$assignment, $issued] as $center) {
            $this->delete('/accounting/cost-centers/'.$center->id)->assertSessionHasErrors('cost_center');
            $this->assertModelExists($center);
        }
    }
}
