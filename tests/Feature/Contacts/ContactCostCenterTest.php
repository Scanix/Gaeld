<?php

namespace Tests\Feature\Contacts;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Contacts\Models\Contact;
use Tests\Security\SecurityTestCase;

class ContactCostCenterTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.analytical' => true]);
        $this->actingAs($this->ownerA)->withSession(['current_organization_id' => $this->orgA->id]);
    }

    public function test_choices_are_scoped_and_default_can_be_retained_or_cleared(): void
    {
        $own = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Active']);
        $inactive = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'X', 'name' => 'Inactive', 'is_active' => false]);
        $foreign = CostCenter::create(['organization_id' => $this->orgB->id, 'code' => 'B', 'name' => 'Foreign']);
        $props = $this->get('/contacts/create')->assertOk()->viewData('page')['props'];
        $this->assertSame(['A'], array_column($props['costCenters'], 'code'));

        $this->post('/contacts', ['name' => 'Customer', 'country' => 'CH', 'currency' => 'CHF', 'default_cost_center_id' => (string) $own->id])->assertRedirect()->assertSessionHasNoErrors();
        $contact = Contact::where('name', 'Customer')->sole();
        $this->assertSame($own->id, $contact->default_cost_center_id);
        $url = '/contacts/'.$contact->uuid;
        foreach ([$inactive->id, $foreign->id] as $id) {
            $this->put($url, ['name' => 'Customer', 'default_cost_center_id' => $id])->assertSessionHasErrors('default_cost_center_id');
        }
        $own->update(['is_active' => false]);
        $edit = $this->get($url.'/edit')->assertOk()->viewData('page')['props'];
        $this->assertSame([], $edit['costCenters']);
        $this->assertSame('A', $edit['contact']['default_cost_center']['code']);
        $this->assertSame($own->id, $edit['contact']['default_cost_center_id']);
        $this->put($url, ['name' => 'Changed'])->assertSessionHasNoErrors();
        $this->assertSame($own->id, $contact->refresh()->default_cost_center_id);
        $this->put($url, ['name' => 'Changed', 'default_cost_center_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($contact->refresh()->default_cost_center_id);
    }

    public function test_disabled_analytics_hides_and_protects_assignments_and_deletion_detaches_the_default(): void
    {
        $own = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Active']);
        $contact = Contact::factory()->for($this->orgA)->create(['default_cost_center_id' => $own->id]);
        config(['features.analytical' => false]);
        $url = '/contacts/'.$contact->uuid;
        $edit = $this->get($url.'/edit')->assertOk()->viewData('page')['props'];
        $this->assertArrayNotHasKey('costCenters', $edit);
        $this->assertArrayNotHasKey('default_cost_center_id', $edit['contact']);
        $this->put($url, ['name' => $contact->name, 'default_cost_center_id' => null])->assertSessionHasErrors('default_cost_center_id');
        $this->assertSame($own->id, $contact->refresh()->default_cost_center_id);
        $own->delete();
        $this->assertNull($contact->refresh()->default_cost_center_id);
    }

    public function test_a_contact_editor_without_accounting_access_cannot_see_or_change_the_default(): void
    {
        $center = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Members']);
        $contact = Contact::factory()->for($this->orgA)->create(['default_cost_center_id' => $center->id]);
        $editor = $this->createUserInOrg($this->orgA, 'employee');
        $editor->givePermissionTo(['contacts.view', 'contacts.edit']);
        $url = '/contacts/'.$contact->uuid;
        $props = $this->actingAs($editor)->get($url.'/edit')->assertOk()->viewData('page')['props'];
        $this->assertArrayNotHasKey('costCenters', $props);
        $this->assertArrayNotHasKey('default_cost_center_id', $props['contact']);
        $this->put($url, ['name' => $contact->name, 'default_cost_center_id' => null])->assertSessionHasErrors('default_cost_center_id');
        $this->assertSame($center->id, $contact->refresh()->default_cost_center_id);
    }
}
