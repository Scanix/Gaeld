<?php

namespace Tests\Feature\Invoicing;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Api\Jobs\DispatchWebhookJob;
use App\Domains\Api\Models\Webhook;
use App\Domains\Api\Models\WebhookCall;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\FinalizeInvoiceAction;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\Role;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Organizations\Services\OrganizationDocumentStorageService;
use App\Domains\Organizations\Services\OrganizationService;
use App\Domains\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Tests\Security\SecurityTestCase;

final class InvoiceDraftMembershipTest extends SecurityTestCase
{
    public static function finalizationRoutes(): iterable
    {
        foreach (['web', 'api', 'immediate'] as $channel) {
            yield $channel.' member' => [$channel, false];
            yield $channel.' demoted member' => [$channel, true];
        }
    }

    #[DataProvider('finalizationRoutes')]
    public function test_current_membership_is_required_before_finalizing(string $channel, bool $demote): void
    {
        Storage::fake('local');
        $member = $this->createUserInOrg($this->orgA);
        $member->update(['onboarding_completed_at' => now()]);
        app(CurrentOrganization::class)->set($this->orgA);
        $actor = $member;
        $changed = false;
        $change = function () use (&$changed, $demote, $actor): void {
            if ($demote && ! $changed) {
                $changed = true;
                app(OrganizationService::class)->changeMemberRole($this->orgA, $actor->fresh(), Role::Viewer);
            }
        };
        $called = false;
        $this->mock(FinalizeInvoiceAction::class, function ($mock) use (&$called): void {
            $mock->shouldReceive('execute')->andReturnUsing(function (Invoice $invoice) use (&$called): Invoice {
                $called = true;

                return $invoice;
            });
        });

        if ($channel === 'immediate') {
            Invoice::created(fn () => DB::afterCommit($change));
            $response = $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id])
                ->post(route('invoices.store'), [
                    'customer_id' => Contact::factory()->for($this->orgA)->create()->id,
                    'issue_date' => '2026-01-10', 'due_date' => '2026-02-10', 'currency' => 'CHF', 'finalize' => true,
                    'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
                ]);
        } else {
            $invoice = Invoice::factory()->for($this->orgA)->create(['status' => 'draft']);
            Gate::after(function (User $user, string $action, ?bool $allowed) use ($change): void {
                if ($allowed && $action === 'finalize') {
                    $change();
                }
            });
            $response = $channel === 'api'
                ? $this->withToken($this->createApiToken($member, $this->orgA))->postJson("/api/v1/invoices/{$invoice->id}/finalize")
                : $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id])->post(route('invoices.finalize', $invoice));
        }
        $this->assertSame($demote, $changed);
        if ($demote) {
            if ($channel === 'immediate') {
                $response->assertRedirect(route('invoices.show', Invoice::sole()))
                    ->assertSessionHas('error', __('app.invoice_saved_without_finalization'));
            } else {
                $response->assertForbidden();
            }
            $this->assertFalse($called);
        } else {
            $channel === 'api' ? $response->assertOk() : $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue($called);
        }
        $this->assertDatabaseMissing('invoices', ['status' => 'sent']);
    }

    public function test_personal_api_write_rechecks_current_role_before_creating_a_draft(): void
    {
        $member = $this->createUserInOrg($this->orgA);
        $customer = Contact::factory()->for($this->orgA)->create();
        $changed = false;
        Gate::after(function (User $actor, string $ability, ?bool $allowed, array $arguments) use (&$changed, $member): void {
            if ($changed || ! $allowed || $ability !== 'create' || ($arguments[0] ?? null) !== Invoice::class) {
                return;
            }
            $changed = true;
            app(OrganizationService::class)->changeMemberRole($this->orgA, $member->fresh(), Role::Viewer);
        });
        $response = $this->withToken($this->createApiToken($member, $this->orgA))->postJson('/api/v1/invoices', [
            'issue_date' => '2026-01-10', 'due_date' => '2026-02-10', 'currency' => 'CHF', 'customer_id' => $customer->uuid,
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
        ]);
        $this->assertTrue($changed);
        $response->assertForbidden();
        $this->assertDatabaseCount('invoices', 0);
    }

    public static function apiDraftRoutes(): array
    {
        return [['update'], ['upsert-create'], ['upsert-update']];
    }

    #[DataProvider('apiDraftRoutes')]
    public function test_personal_api_rechecks_the_current_role_before_draft_changes(string $channel): void
    {
        $member = $this->createUserInOrg($this->orgA);
        $customer = Contact::factory()->for($this->orgA)->create();
        $reference = ['external_source' => 'private-test', 'external_id' => 'receipt-123'];
        $invoice = $channel === 'upsert-create' ? null : Invoice::factory()->for($this->orgA)->for($customer, 'customer')->create([
            ...$reference, 'status' => 'draft', 'notes' => 'original',
        ]);
        $changed = false;
        Gate::after(function (User $actor, string $ability, ?bool $allowed, array $arguments) use (&$changed, $member, $invoice): void {
            if ($changed || ! $allowed || $ability !== ($invoice ? 'update' : 'create')) {
                return;
            }
            $changed = true;
            app(OrganizationService::class)->changeMemberRole($this->orgA, $member->fresh(), Role::Viewer);
        });
        $this->withToken($this->createApiToken($member, $this->orgA));
        if ($channel === 'update') {
            $response = $this->patchJson("/api/v1/invoices/{$invoice->id}", ['notes' => 'changed']);
        } else {
            $response = $this->postJson('/api/v1/invoices/upsert', [
                ...$reference, 'notes' => 'changed', 'issue_date' => '2026-01-10', 'due_date' => '2026-02-10',
                'currency' => 'CHF', 'customer_id' => $customer->uuid,
                'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
            ]);
        }
        $this->assertTrue($changed);
        $response->assertForbidden();
        if ($invoice) {
            $this->assertSame('original', $invoice->refresh()->notes);
        } else {
            $this->assertDatabaseCount('invoices', 0);
        }
    }

    public static function changes(): array
    {
        return [
            'create' => ['create', false, false],
            'update' => ['update', false, false],
            'replace a supporting document' => ['update', true, false],
            'demotion in another organization' => ['create', false, true],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_write_uses_the_current_role_in_the_invoice_organization(string $ability, bool $replace, bool $other): void
    {
        Storage::fake('local');
        $member = $this->createUserInOrg($this->orgB);
        $member->update(['onboarding_completed_at' => now()]);
        $this->orgA->users()->attach($member->id, ['role' => 'member']);
        $this->assignOrganizationRole($member, $this->orgA, 'member');
        app(CurrentOrganization::class)->set($this->orgA);
        $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id]);
        $form = [
            'issue_date' => '2026-01-10', 'due_date' => '2026-02-10', 'currency' => 'CHF',
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
        ];
        $invoice = null;
        if ($ability === 'update') {
            $this->post(route('invoices.store'), $form)->assertRedirect()->assertSessionHasNoErrors();
            $invoice = Invoice::query()->sole();
            $form['number'] = $invoice->number;
            $form['lines'][0]['unit_price'] = '85.00';
            if ($replace) {
                $form['justificatif'] = UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n% Test receipt\n%%EOF\n");
            }
        }

        // Reproduce a demotion after the form's first successful policy check.
        // A separate model instance leaves the current request's role cache intact.
        $changed = false;
        $tenant = $other ? $this->orgB : $this->orgA;
        Gate::after(function (User $actor, string $action, ?bool $allowed, array $arguments) use (&$changed, $ability, $member, $tenant): void {
            $subject = $arguments[0] ?? null;
            if ($changed || ! $allowed || ! $actor->is($member) || $action !== $ability
                || ($subject !== Invoice::class && ! $subject instanceof Invoice)) {
                return;
            }
            $changed = true;
            app(OrganizationService::class)->changeMemberRole($tenant, $member->fresh(), Role::Viewer);
            // A prior policy lookup may have selected a different permissions team.
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->orgB->id);
        });

        $level = DB::transactionLevel();
        $response = $invoice
            ? $this->post(route('invoices.update', $invoice), $form, ['X-HTTP-Method-Override' => 'PUT'])
            : $this->post(route('invoices.store'), $form);
        $this->assertTrue($changed);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame($this->orgB->id, app(PermissionRegistrar::class)->getPermissionsTeamId());
        if ($other) {
            $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($this->orgA->id, Invoice::query()->sole()->organization_id);

            return;
        }
        $response->assertForbidden();
        if ($invoice) {
            $this->assertSame('100.00', (string) $invoice->fresh()->total);
            $this->assertNull($invoice->fresh()->justificatif_path);
        } else {
            $this->assertDatabaseCount('invoices', 0);
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, app(OrganizationDocumentStorageService::class)->bytesUsed($this->orgA));
    }

    public function test_a_creator_without_finalize_can_only_save_a_draft(): void
    {
        Storage::fake('local');
        $member = $this->createUserInOrg($this->orgA);
        $member->update(['onboarding_completed_at' => now()]);
        app(CurrentOrganization::class)->set($this->orgA);
        SpatieRole::findByName('member', 'web')->revokePermissionTo(Permission::InvoicingFinalize);
        $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id]);
        $form = [
            'customer_id' => Contact::factory()->for($this->orgA)->create()->id,
            'issue_date' => '2026-01-10', 'due_date' => '2026-02-10', 'currency' => 'CHF',
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
        ];

        $this->post(route('invoices.store'), [
            ...$form, 'finalize' => true,
            'justificatif' => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n% Test receipt\n%%EOF\n"),
        ])->assertForbidden();

        $this->assertDatabaseCount('invoices', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, app(OrganizationDocumentStorageService::class)->bytesUsed($this->orgA));

        $this->post(route('invoices.store'), $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['organization_id' => $this->orgA->id, 'status' => 'draft']);
    }

    public static function webCopies(): array
    {
        return [['duplicate'], ['creditNote']];
    }

    #[DataProvider('webCopies')]
    public function test_a_demotion_prevents_copying_an_invoice(string $ability): void
    {
        $member = $this->createUserInOrg($this->orgA);
        $member->update(['onboarding_completed_at' => now()]);
        app(CurrentOrganization::class)->set($this->orgA);
        $invoice = Invoice::factory()->for($this->orgA)->sent()->create();
        $changed = false;
        Gate::after(function (User $actor, string $action, ?bool $allowed) use ($ability, $member, &$changed): void {
            if ($allowed && $action === $ability && ! $changed) {
                $changed = true;
                app(OrganizationService::class)->changeMemberRole($this->orgA, $member->fresh(), Role::Viewer);
            }
        });

        $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id])
            ->post(route('invoices.'.$ability, $invoice))->assertForbidden();
        $this->assertTrue($changed);
        $this->assertDatabaseCount('invoices', 1);
    }

    public static function tokenChanges(): iterable
    {
        foreach (TokenType::cases() as $type) {
            foreach (['delete', 'restrict', 'rotate', 'expire'] as $operation) {
                yield $type->value.' '.$operation => [$type, $operation];
            }
        }
    }

    #[DataProvider('tokenChanges')]
    public function test_token_must_still_authorize_the_write(TokenType $type, string $operation): void
    {
        app(CurrentOrganization::class)->set($this->orgA);
        $invoice = Invoice::factory()->for($this->orgA)->sent()->create();
        $token = $this->ownerA->createToken('invoice-test', ['*']);
        $token->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);
        $changed = false;
        Gate::after(function (User $actor, string $ability, ?bool $allowed) use ($token, $operation, &$changed): void {
            if ($allowed && $ability === 'creditNote' && ! $changed) {
                $changed = true;
                match ($operation) {
                    'delete' => $token->accessToken->delete(),
                    'restrict' => $token->accessToken->update(['abilities' => ['invoicing.view']]),
                    'rotate' => $token->accessToken->update(['token' => hash('sha256', random_bytes(32))]),
                    'expire' => $token->accessToken->update(['expires_at' => now()->subMinute()]),
                };
            }
        });

        $this->withToken($token->plainTextToken)
            ->postJson("/api/v1/invoices/{$invoice->id}/credit-note")->assertForbidden();
        $this->assertTrue($changed);
        $this->assertDatabaseCount('invoices', 1);
    }

    public static function withdrawalAfterDraft(): array
    {
        return [['demote'], ['remove']];
    }

    #[DataProvider('withdrawalAfterDraft')]
    public function test_immediate_finalization_after_a_permission_change_keeps_the_same_draft_and_receipt(string $change): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        Queue::fake([DispatchWebhookJob::class]);
        app(CurrentOrganization::class)->set($this->orgA);
        $member = $this->createUserInOrg($this->orgA);
        $member->update(['onboarding_completed_at' => now()]);
        $this->actingAs($member)->withSession(['current_organization_id' => $this->orgA->id]);

        Webhook::create([
            'organization_id' => $this->orgA->id, 'url' => 'https://example.com/hook',
            'secret' => bin2hex(random_bytes(32)), 'events' => ['invoice.created', 'invoice.finalized'], 'is_active' => true,
        ]);
        foreach (['1100' => AccountType::Asset, '3000' => AccountType::Revenue] as $code => $type) {
            Account::create(['organization_id' => $this->orgA->id, 'code' => (string) $code, 'name' => (string) $code, 'type' => $type]);
        }

        $startLevel = DB::transactionLevel();
        $atCommit = null;
        Invoice::created(function () use ($member, $change, &$atCommit): void {
            DB::afterCommit(function () use ($member, $change, &$atCommit): void {
                $atCommit = DB::transactionLevel();
                $service = app(OrganizationService::class);
                if ($change === 'remove') {
                    $service->removeMember($this->orgA, $member->fresh());
                } else {
                    $service->changeMemberRole($this->orgA, $member->fresh(), Role::Viewer);
                }
            });
        });

        $pdf = "%PDF-1.4\n% Test receipt\n%%EOF\n";
        $form = [
            'customer_id' => Contact::factory()->for($this->orgA)->create()->id,
            'issue_date' => '2026-01-10', 'due_date' => '2026-02-10', 'currency' => 'CHF', 'finalize' => true,
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => '100.00']],
        ];
        $response = $this->post(route('invoices.store'), [
            ...$form, 'justificatif' => UploadedFile::fake()->createWithContent('receipt.pdf', $pdf),
        ]);
        $this->assertSame($startLevel, $atCommit);
        $invoice = Invoice::sole();
        $this->assertSame('draft', $invoice->status->value);
        $this->assertNull($invoice->journal_entry_id);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('issued_document_files', [
            'document_type' => 'supporting_invoice', 'document_id' => $invoice->id, 'checksum_sha256' => hash('sha256', $pdf),
        ]);
        $this->assertSame('invoice.created', WebhookCall::sole()->event);
        Queue::assertPushed(DispatchWebhookJob::class, 1);

        if ($change === 'remove') {
            $response->assertForbidden()->assertHeaderMissing('Location')->assertDontSee($invoice->id);

            return;
        }
        $response->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('error', __('app.invoice_saved_without_finalization'))->assertSessionMissing('success');
        $download = route('invoices.justificatif.download', $invoice);
        $this->assertSame($pdf, $this->get($download)->assertOk()->streamedContent());
        $this->post(route('invoices.store'), $form)->assertForbidden();
        $this->assertDatabaseCount('invoices', 1);

        app(OrganizationService::class)->changeMemberRole($this->orgA, $member->fresh(), Role::Member);
        $this->actingAs($member->fresh())->withSession(['current_organization_id' => $this->orgA->id])
            ->post(route('invoices.finalize', $invoice))->assertRedirect()->assertSessionMissing('error');
        $this->assertSame($invoice->id, Invoice::sole()->id);
        $this->assertSame('sent', $invoice->refresh()->status->value);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseHas('journal_entries', ['id' => $invoice->journal_entry_id]);
        $this->assertSame($pdf, $this->get($download)->assertOk()->streamedContent());
        $this->assertDatabaseCount('webhook_calls', 2);
        $this->assertDatabaseHas('webhook_calls', ['event' => 'invoice.finalized']);
        Queue::assertPushed(DispatchWebhookJob::class, 2);
    }
}
