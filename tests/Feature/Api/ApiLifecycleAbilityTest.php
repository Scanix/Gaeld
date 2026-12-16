<?php

namespace Tests\Feature\Api;

use App\Domains\Api\Enums\TokenType;
use App\Domains\Expenses\Enums\ExpenseStatus;
use App\Domains\Expenses\Models\Expense;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Role;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Organizations\Services\OrganizationService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\SecurityTestCase;

class ApiLifecycleAbilityTest extends SecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['features.api_access' => true]);
        app(CurrentOrganization::class)->set($this->orgA);
    }

    public static function creditNoteRoles(): iterable
    {
        foreach (TokenType::cases() as $type) {
            yield $type->value.' read only' => [$type, 'owner', ['invoicing.view'], false];
            yield $type->value.' create only' => [$type, 'owner', ['invoicing.create'], false];
            yield $type->value.' read and create' => [$type, 'owner', ['invoicing.view', 'invoicing.create'], true];
            yield $type->value.' administrator' => [$type, 'owner', ['*'], true];
        }
        yield 'viewer with broad personal grant' => [TokenType::Personal, 'viewer', ['*'], false];
        yield 'member with read and create' => [TokenType::Personal, 'member', ['invoicing.view', 'invoicing.create'], true];
    }

    /** @param list<string> $abilities */
    #[DataProvider('creditNoteRoles')]
    public function test_credit_note_requires_read_and_create_for_the_organization(TokenType $type, string $role, array $abilities, bool $allowed): void
    {
        $source = Invoice::factory()->for($this->orgA)->sent()->create();
        $issuer = $role === 'owner' ? $this->ownerA : $this->createUserInOrg($this->orgA, $role);
        $token = $issuer->createToken('credit-note-test', $abilities);
        $token->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);

        $response = $this->withToken($token->plainTextToken)->postJson("/api/v1/invoices/{$source->id}/credit-note");
        if ($allowed) {
            $response->assertCreated();
            $this->assertDatabaseHas('invoices', [
                'organization_id' => $this->orgA->id, 'related_invoice_id' => $source->id,
                'status' => InvoiceStatus::Draft, 'type' => InvoiceType::CreditNote,
            ]);
        } else {
            $response->assertForbidden();
            $this->assertDatabaseMissing('invoices', ['related_invoice_id' => $source->id]);
        }
        $this->assertSame(InvoiceStatus::Sent, $source->fresh()->status);
    }

    public function test_credit_note_replay_checks_the_current_personal_role_without_duplicating_the_credit(): void
    {
        $source = Invoice::factory()->for($this->orgA)->sent()->create();
        $member = $this->createUserInOrg($this->orgA);
        $token = $this->createApiToken($member, $this->orgA);
        $this->withToken($token)->withHeader('Idempotency-Key', 'credit-note-replay');
        $url = "/api/v1/invoices/{$source->id}/credit-note";
        $first = $this->postJson($url)->assertCreated();
        $this->postJson($url)->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));
        app(OrganizationService::class)->changeMemberRole(
            $this->orgA, $member->fresh(), Role::Viewer,
        );
        $this->app['auth']->forgetGuards();
        $this->postJson($url)->assertForbidden();
        $this->assertSame(1, Invoice::where('related_invoice_id', $source->id)->count());
    }

    public function test_invoice_finalize_requires_the_invoice_finalize_ability(): void
    {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->orgA->id,
            'status' => InvoiceStatus::Draft,
        ]);
        $token = $this->createTokenWithAbilities(['invoicing.create']);

        $this->withToken($token)
            ->postJson("/api/v1/invoices/{$invoice->id}/finalize")
            ->assertForbidden();
    }

    public function test_invoice_payment_requires_the_record_payment_ability(): void
    {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->orgA->id,
            'status' => InvoiceStatus::Sent,
        ]);
        $token = $this->createTokenWithAbilities(['invoicing.view']);

        $this->withToken($token)
            ->postJson("/api/v1/invoices/{$invoice->id}/record-payment", [
                'amount' => '10.00',
                'payment_date' => '2026-08-21',
                'payment_method' => 'bank',
            ])
            ->assertForbidden();
    }

    public function test_expense_approval_requires_the_expense_approve_ability(): void
    {
        $expense = Expense::factory()->create([
            'organization_id' => $this->orgA->id,
            'status' => ExpenseStatus::Pending,
        ]);
        $token = $this->createTokenWithAbilities(['expenses.edit']);

        $this->withToken($token)
            ->postJson("/api/v1/expenses/{$expense->id}/approve")
            ->assertForbidden();
    }

    /** @param list<string> $abilities */
    private function createTokenWithAbilities(array $abilities): string
    {
        $result = $this->ownerA->createToken('lifecycle-ability-test', $abilities);
        $result->accessToken->update([
            'organization_id' => $this->orgA->id,
            'type' => TokenType::Personal,
        ]);

        return $result->plainTextToken;
    }
}
