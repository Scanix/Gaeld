<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\SecurityTestCase;

class InvoiceLineCostCenterApiTest extends SecurityTestCase
{
    private CostCenter $center;

    private Contact $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.analytical' => true]);
        $this->withToken($this->createApiToken($this->ownerA, $this->orgA));
        $this->customer = Contact::create(['name' => 'Client']);
        $this->center = CostCenter::create(['code' => 'MEM', 'name' => 'Members']);
    }

    public function test_api_upsert_detects_only_the_override_changing_and_sparse_updates_preserve_it(): void
    {
        $payload = $this->payload() + ['external_source' => 'shop', 'external_id' => '123'];
        $url = '/api/v1/invoices/upsert';
        $created = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.lines.0.cost_center_id', (string) $this->center->id)
            ->assertJsonMissingPath('data.lines.0.issued_cost_center_id');
        $id = $created->json('data.id');
        $this->withHeader('Idempotency-Key', 'unchanged')->postJson($url, $payload)
            ->assertOk()->assertJsonPath('data.lines.0.id', $created->json('data.lines.0.id'));

        $other = CostCenter::create(['code' => 'GUEST', 'name' => 'Guests']);
        $payload['lines'][0]['cost_center_id'] = (string) $other->id;
        $this->withHeader('Idempotency-Key', 'changed')->postJson($url, $payload)
            ->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.lines.0.cost_center_id', (string) $other->id);
        $this->withHeader('Idempotency-Key', 'header')->putJson('/api/v1/invoices/'.$id, ['notes' => 'Edited'])
            ->assertOk()->assertJsonPath('data.lines.0.cost_center_id', (string) $other->id);

        $payload['lines'][0]['cost_center_id'] = null;
        $this->withHeader('Idempotency-Key', 'clear')->postJson($url, $payload)
            ->assertOk()->assertJsonMissingPath('data.lines.0.cost_center_id');
        $this->assertNull(Invoice::query()->findOrFail($id)->lines()->sole()->cost_center_id);
    }

    public function test_overrides_must_be_active_local_and_enabled_and_issued_values_are_never_input(): void
    {
        $foreign = CostCenter::create(['organization_id' => $this->orgB->id, 'code' => 'OTHER', 'name' => 'Other']);
        $inactive = CostCenter::create(['code' => 'OLD', 'name' => 'Old', 'is_active' => false]);
        $payload = $this->payload();
        foreach ([$inactive->id, $foreign->id, 'invalid', true] as $value) {
            $payload['lines'][0]['cost_center_id'] = $value;
            $this->postJson('/api/v1/invoices', $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('lines.0.cost_center_id');
        }
        $payload = $this->payload();
        $payload['lines'][0]['issued_cost_center_id'] = $this->center->id;
        $this->postJson('/api/v1/invoices', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.issued_cost_center_id');
        config(['features.analytical' => false]);
        $this->postJson('/api/v1/invoices', $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.cost_center_id');
        $this->assertDatabaseCount('invoices', 0);
    }

    public static function limitedTokenTypes(): array
    {
        return [[TokenType::Personal], [TokenType::Organization]];
    }

    #[DataProvider('limitedTokenTypes')]
    public function test_invoice_only_token_cannot_read_change_replay_or_discard_an_assignment(TokenType $type): void
    {
        $payload = $this->payload();
        $created = $this->withHeader('Idempotency-Key', 'private-invoice')->postJson('/api/v1/invoices', $payload)->assertCreated();
        $id = $created->json('data.id');
        $url = '/api/v1/invoices/'.$id;
        $line = $created->json('data.lines.0');
        $this->customer->update(['default_cost_center_id' => $this->center->id]);
        $plain = $payload;
        unset($plain['lines'][0]['cost_center_id']);
        $this->withHeader('Idempotency-Key', 'private-customer')->postJson('/api/v1/invoices', $plain)
            ->assertCreated()->assertJsonMissingPath('data.customer.default_cost_center_id');
        $this->withHeader('Idempotency-Key', 'private-edit')->putJson($url, ['notes' => 'Owner edit'])
            ->assertOk()->assertJsonPath('data.lines.0.cost_center_id', (string) $this->center->id);
        $token = $this->ownerA->createToken('invoicing', [Permission::InvoicingView->value, Permission::InvoicingEdit->value, Permission::InvoicingCreate->value]);
        $token->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);
        auth()->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson($url)->assertOk()
            ->assertJsonMissingPath('data.lines.0.cost_center_id')->assertJsonMissingPath('data.lines.0.issued_cost_center_id')
            ->assertJsonMissingPath('data.customer.default_cost_center_id');
        $this->putJson($url, ['notes' => 'Owner edit'])->assertForbidden()->assertJsonMissingPath('data');
        $this->withHeader('Idempotency-Key', 'private-invoice')->postJson('/api/v1/invoices', $payload)
            ->assertForbidden()->assertJsonMissingPath('data');
        $this->withoutHeader('Idempotency-Key');

        $payload['lines'][0]['cost_center_id'] = null;
        $this->putJson($url, ['lines' => $payload['lines']])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.cost_center_id');
        unset($payload['lines'][0]['cost_center_id']);
        $this->putJson($url, ['notes' => 'Must roll back', 'lines' => $payload['lines']])->assertUnprocessable();
        $this->assertSame('Owner edit', Invoice::query()->findOrFail($id)->notes);

        $payload['lines'][0]['id'] = $line['id'];
        $payload['lines'][0]['description'] = 'Revised';
        $this->putJson($url, ['lines' => $payload['lines']])->assertOk()
            ->assertJsonPath('data.lines.0.description', 'Revised')->assertJsonMissingPath('data.lines.0.cost_center_id');
        $this->assertSame($this->center->id, Invoice::query()->findOrFail($id)->lines()->sole()->cost_center_id);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'issue_date' => '2026-12-01',
            'customer_id' => $this->customer->uuid,
            'lines' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => 100, 'cost_center_id' => $this->center->id]],
        ];
    }
}
