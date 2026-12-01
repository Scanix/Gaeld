<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Services\CurrentOrganization;
use Tests\Security\SecurityTestCase;

/**
 * Regression coverage for InvoiceApiController::completeUpdatePayload().
 *
 * Previously this took an explicit $organizationId parameter (inconsistent
 * with ExpenseApiController's equivalent helper, which reads it from the
 * model). Standardized to read $invoice->organization_id directly — this
 * test locks in that a sparse PUT update still resolves the correct
 * organization_id and succeeds.
 */
class InvoiceApiUpdateTest extends SecurityTestCase
{
    public function test_commercial_references_on_creation_and_sparse_updates(): void
    {
        config(['features.api_access' => true]);
        app(CurrentOrganization::class)->set($this->orgA);
        $customer = Contact::create(['name' => 'Commercial reference client']);
        $token = $this->createApiToken($this->ownerA, $this->orgA);
        $references = [
            'customer_reference' => 'DEPT-17',
            'purchase_order_reference' => 'PO-23',
            'delivery_reference' => 'SHIP-12',
        ];

        $created = $this->withToken($token)->postJson('/api/v1/invoices', [
            ...$references,
            'customer_id' => $customer->uuid,
            'number' => 'COMM-0001',
            'issue_date' => '2026-11-23',
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertCreated();
        foreach ($references as $field => $value) {
            $created->assertJsonPath('data.'.$field, $value);
        }
        $id = $created->json('data.id');
        $path = '/api/v1/invoices/'.$id;
        $this->withHeader('Idempotency-Key', 'commercial-reference-change')
            ->putJson($path, ['delivery_reference' => null, 'customer_reference' => 'DEPT-18'])
            ->assertOk()->assertJsonPath('data.customer_reference', 'DEPT-18')
            ->assertJsonPath('data.delivery_reference', null)->assertJsonPath('data.purchase_order_reference', 'PO-23');
        $this->withHeader('Idempotency-Key', 'commercial-reference-length')
            ->putJson($path, ['purchase_order_reference' => str_repeat('a', 121)])
            ->assertUnprocessable()->assertJsonValidationErrors('purchase_order_reference');
        Invoice::findOrFail($id)->update(['status' => 'sent']);
        $this->withHeader('Idempotency-Key', 'commercial-reference-final')
            ->putJson($path, ['customer_reference' => 'edit'])->assertForbidden();
        $this->assertSame('DEPT-18', Invoice::findOrFail($id)->customer_reference);
    }

    public function test_notes_only_update_preserves_discounted_and_typed_lines_and_their_ids(): void
    {
        config(['features.api_access' => true]);
        app(CurrentOrganization::class)->set($this->orgA);
        $customer = Contact::create(['organization_id' => $this->orgA->id, 'name' => 'Discounted invoice client']);
        $invoice = Invoice::factory()->create(['organization_id' => $this->orgA->id, 'customer_id' => $customer->id, 'status' => 'draft']);
        $invoice->lines()->createMany([
            ['type' => 'item', 'description' => 'Work', 'quantity' => 1, 'unit_price' => 100, 'discount_percent' => 10, 'unit' => 'HUR', 'amount' => 90, 'vat_amount' => 0, 'sort_order' => 0],
            ['type' => 'discount', 'discount_type' => 'percentage', 'description' => 'Loyalty', 'quantity' => 1, 'unit_price' => 10, 'amount' => 9, 'vat_amount' => 0, 'sort_order' => 1],
            ['type' => 'text', 'description' => 'Note', 'quantity' => 0, 'unit_price' => 0, 'amount' => 0, 'vat_amount' => 0, 'sort_order' => 2],
        ]);
        $invoice->recalculate();
        $before = $invoice->lines()->orderBy('id')->get()->toArray();
        $this->withToken($this->createApiToken($this->ownerA, $this->orgA))
            ->putJson("/api/v1/invoices/{$invoice->id}", ['notes' => 'Revised'])
            ->assertOk()->assertJsonPath('data.notes', 'Revised')->assertJsonPath('data.total', '81.00')
            ->assertJsonFragment(['description' => 'Work', 'discount_percent' => '10.00', 'unit' => 'HUR']);
        $this->assertSame($before, $invoice->lines()->orderBy('id')->get()->toArray());
    }

    public function test_upsert_replays_an_unchanged_unit_and_allows_a_draft_unit_change(): void
    {
        config(['features.api_access' => true]);
        app(CurrentOrganization::class)->set($this->orgA);
        $customer = Contact::create(['name' => 'Workshop AG']);
        $this->withToken($this->createApiToken($this->ownerA, $this->orgA));
        $url = '/api/v1/invoices/upsert';
        $payload = [
            'external_source' => 'workshop', 'external_id' => 'invoice-7',
            'issue_date' => '2026-11-30', 'customer_id' => $customer->uuid,
            'lines' => [['description' => 'Work', 'quantity' => 2, 'unit_price' => '15.00', 'discount_percent' => 10, 'unit' => 'HUR']],
        ];
        $created = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.lines.0.unit', 'HUR');
        $this->withHeader('Idempotency-Key', 'replay-unit')->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'))->assertJsonPath('data.lines.0.id', $created->json('data.lines.0.id'));
        $payload['lines'][0]['unit'] = 'DAY';
        $this->withHeader('Idempotency-Key', 'update-unit')->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.lines.0.unit', 'DAY')->assertJsonPath('data.total', '27.00');
        $payload['lines'][0]['unit'] = 'UNKNOWN';
        $this->withHeader('Idempotency-Key', 'invalid-unit')->postJson($url, $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('lines.0.unit');
    }

    public function test_sparse_update_resolves_organization_id_from_the_model(): void
    {
        config(['features.api_access' => true]);
        app(CurrentOrganization::class)->set($this->orgA);

        Account::create([
            'organization_id' => $this->orgA->id,
            'code' => '1100',
            'name' => 'Accounts Receivable',
            'type' => AccountType::Asset->value,
        ]);

        $vatRate = VatRate::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Standard',
            'rate' => 8.10,
            'code' => 'NORMAL',
            'is_default' => true,
        ]);

        $customer = Contact::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Client AG',
        ]);

        $invoice = Invoice::factory()->create([
            'organization_id' => $this->orgA->id,
            'customer_id' => $customer->id,
        ]);
        $invoice->lines()->create([
            'description' => 'Consulting',
            'quantity' => '1.00',
            'unit_price' => '100.00',
            'amount' => '100.00',
            'vat_rate_id' => $vatRate->id,
            'vat_amount' => '8.10',
        ]);

        $token = $this->createApiToken($this->ownerA, $this->orgA);

        // Sparse update: only touch the due_date, omit everything else.
        $response = $this->withToken($token)->putJson("/api/v1/invoices/{$invoice->id}", [
            'due_date' => now()->addDays(45)->toDateString(),
        ]);

        $response->assertOk();

        $invoice->refresh();
        $this->assertSame($this->orgA->id, $invoice->organization_id);
        $this->assertSame(now()->addDays(45)->toDateString(), $invoice->due_date->toDateString());

        $invoice->update(['due_date' => null]);

        $secondToken = $this->createApiToken($this->ownerA, $this->orgA);

        $this->withToken($secondToken)
            ->withHeader('Idempotency-Key', 'invoice-null-due-date-update')
            ->putJson("/api/v1/invoices/{$invoice->id}", ['currency' => 'CHF'])
            ->assertOk();

        $this->assertNull($invoice->fresh()->due_date);
    }
}
