<?php

namespace Tests\Feature\Api;

use App\Domains\Organizations\Services\CurrentOrganization;
use Tests\Security\SecurityTestCase;

class ContactCustomerNumberApiTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app(CurrentOrganization::class)->set($this->orgA);
        $this->withToken($this->createApiToken($this->ownerA, $this->orgA));
    }

    public function test_number_can_be_written_searched_and_cleared_but_not_duplicated(): void
    {
        $id = $this->postJson('/api/v1/contacts', ['name' => 'First', 'customer_number' => '0042'])
            ->assertCreated()->assertJsonPath('data.customer_number', '0042')->json('data.id');
        $this->postJson('/api/v1/customers', ['name' => 'Second', 'customer_number' => '0042'])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_number');
        $this->getJson('/api/v1/contacts?search=0042')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        $this->withHeader('Idempotency-Key', 'keep-number')->patchJson("/api/v1/contacts/{$id}", ['customer_number' => '0042', 'city' => 'Lausanne'])->assertOk();
        $this->withHeader('Idempotency-Key', 'omit-number')->patchJson("/api/v1/contacts/{$id}", ['city' => 'Yverdon'])->assertOk()->assertJsonPath('data.customer_number', '0042');
        $this->withHeader('Idempotency-Key', 'clear-number')->patchJson("/api/v1/contacts/{$id}", ['customer_number' => null])->assertOk()->assertJsonPath('data.customer_number', null);
    }

    public function test_repeated_upsert_does_not_conflict_with_its_own_number(): void
    {
        $payload = ['external_source' => 'shop', 'external_id' => 'c-1', 'name' => 'Synced', 'customer_number' => '0042'];
        $id = $this->postJson('/api/v1/contacts/upsert', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/contacts/upsert', $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/contacts/upsert', [...$payload, 'external_id' => 'c-2'])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_number');
    }
}
