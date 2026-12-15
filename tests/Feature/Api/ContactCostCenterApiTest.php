<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Contacts\Models\Contact;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\SecurityTestCase;

class ContactCostCenterApiTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.analytical' => true]);
        $this->withToken($this->createApiToken($this->ownerA, $this->orgA));
    }

    public function test_customer_and_contact_aliases_share_the_default_and_preserve_it_on_partial_edits(): void
    {
        $center = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Members']);
        $payload = ['external_id' => '42', 'external_source' => 'erp', 'name' => 'Customer'];
        $id = $this->postJson('/api/v1/customers/upsert', $payload + ['default_cost_center_id' => (string) $center->id])
            ->assertCreated()->assertJsonPath('data.default_cost_center_id', (string) $center->id)->json('data.id');
        $this->patchJson("/api/v1/contacts/{$id}", ['city' => 'Zug'])
            ->assertOk()->assertJsonPath('data.default_cost_center_id', (string) $center->id);
        $this->getJson('/api/v1/customers')->assertOk()->assertJsonPath('data.0.default_cost_center_id', (string) $center->id);
        $this->postJson('/api/v1/contacts/upsert', $payload + ['default_cost_center_id' => null])
            ->assertOk()->assertJsonMissingPath('data.default_cost_center_id');
        $this->assertNull(Contact::where('uuid', $id)->sole()->default_cost_center_id);
    }

    public function test_foreign_inactive_and_disabled_defaults_are_rejected_and_hidden_when_disabled(): void
    {
        $foreign = CostCenter::create(['organization_id' => $this->orgB->id, 'code' => 'B', 'name' => 'Other']);
        $inactive = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'X', 'name' => 'Inactive', 'is_active' => false]);
        foreach ([$foreign->id, $inactive->id] as $id) {
            $this->postJson('/api/v1/contacts', ['name' => 'Rejected', 'default_cost_center_id' => $id])
                ->assertUnprocessable()->assertJsonValidationErrors('default_cost_center_id');
        }
        $center = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Active']);
        $customer = Contact::factory()->for($this->orgA)->create(['default_cost_center_id' => $center->id]);
        config(['features.analytical' => false]);
        $this->getJson("/api/v1/customers/{$customer->uuid}")->assertOk()->assertJsonMissingPath('data.default_cost_center_id');
        $this->patchJson("/api/v1/customers/{$customer->uuid}", ['default_cost_center_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('default_cost_center_id');
        $this->assertSame($center->id, $customer->refresh()->default_cost_center_id);
    }

    public static function tokenTypes(): array
    {
        return [[TokenType::Personal], [TokenType::Organization]];
    }

    #[DataProvider('tokenTypes')]
    public function test_contacts_only_tokens_cannot_read_assign_or_replay_a_default(TokenType $type): void
    {
        $center = CostCenter::create(['organization_id' => $this->orgA->id, 'code' => 'A', 'name' => 'Members']);
        $payload = ['name' => 'Original', 'default_cost_center_id' => $center->id];
        $this->withHeader('Idempotency-Key', 'original-contact');
        $id = $this->postJson('/api/v1/contacts', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/contacts', $payload)->assertCreated()->assertJsonPath('data.default_cost_center_id', (string) $center->id);
        $limited = $this->ownerA->createToken('contacts only', ['contacts.view', 'contacts.create', 'contacts.edit']);
        $limited->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);
        Auth::forgetGuards();
        $this->withToken($limited->plainTextToken)->getJson("/api/v1/contacts/{$id}")
            ->assertOk()->assertJsonMissingPath('data.default_cost_center_id');
        $this->postJson('/api/v1/contacts', $payload)->assertForbidden()->assertJsonMissingPath('data');
        $this->withHeader('Idempotency-Key', 'contact-update')->patchJson("/api/v1/customers/{$id}", ['default_cost_center_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('default_cost_center_id');
        $this->assertSame($center->id, Contact::where('uuid', $id)->sole()->default_cost_center_id);
    }
}
