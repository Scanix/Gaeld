<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class ManualJournalEntryTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Account $bank;

    private Account $revenue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        $this->bank = Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1020',
            'name' => 'Bank',
            'type' => AccountType::Asset->value,
        ]);

        $this->revenue = Account::create([
            'organization_id' => $this->organization->id,
            'code' => '3000',
            'name' => 'Revenue',
            'type' => AccountType::Revenue->value,
        ]);
    }

    public function test_create_form_renders_with_accounts(): void
    {
        $response = $this->actAsOrg()->get('/accounting/journal-entries/create');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Accounting/JournalEntryCreate')
            ->has('accounts', 2));
    }

    public function test_show_renders_a_journal_entry_with_its_lines(): void
    {
        $entry = JournalEntry::create([
            'organization_id' => $this->organization->id,
            'date' => '2026-03-15',
            'reference' => 'JE-SHOW-1',
            'description' => 'Visible journal entry',
            'is_posted' => false,
        ]);
        TransactionLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => $this->bank->id,
            'debit' => '250.00',
            'credit' => '0.00',
        ]);
        TransactionLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => $this->revenue->id,
            'debit' => '0.00',
            'credit' => '250.00',
        ]);
        $entry->update(['is_posted' => true]);

        $this->actAsOrg()
            ->get(route('accounting.journal-entries.show', $entry))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Accounting/JournalEntryShow')
                ->where('entry.reference', 'JE-SHOW-1')
                ->has('entry.lines', 2));
    }

    public function test_store_posts_a_balanced_entry(): void
    {
        $response = $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-MAN-1',
            'description' => 'Manual entry',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '250.00', 'credit' => '0', 'description' => ''],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '250.00', 'description' => ''],
            ],
        ]);

        $response->assertRedirect('/accounting/journal-entries');

        $this->assertDatabaseHas('journal_entries', [
            'organization_id' => $this->organization->id,
            'reference' => 'JE-MAN-1',
            'is_posted' => true,
        ]);
    }

    public function test_store_can_save_as_draft(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-DRAFT-1',
            'description' => 'Draft',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0', 'description' => ''],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00', 'description' => ''],
            ],
        ]);

        $this->assertDatabaseHas('journal_entries', [
            'reference' => 'JE-DRAFT-1',
            'is_posted' => false,
        ]);
    }

    public function test_manual_draft_can_assign_reassign_and_clear_a_centre(): void
    {
        config(['features.analytical' => true]);
        $first = CostCenter::create(['organization_id' => $this->organization->id, 'code' => 'A', 'name' => 'Members']);
        $second = CostCenter::create(['organization_id' => $this->organization->id, 'code' => 'B', 'name' => 'Guests']);
        $this->actAsOrg()->get('/accounting/journal-entries/create')->assertOk()
            ->assertInertia(fn ($page) => $page->has('costCenters', 2)->where('costCenters.0.code', 'A'));

        $payload = $this->draftWithCenter($first);
        $this->actAsOrg()->post('/accounting/journal-entries', $payload)->assertSessionHas('success');
        $entry = JournalEntry::query()->sole();
        $url = '/accounting/journal-entries/'.$entry->id;
        $this->actAsOrg()->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->has('costCenters', 2)->where('entry.lines.1.cost_center.code', 'A')->has('entry.lines.1.account'));
        $this->actAsOrg()->get('/accounting/journal-entries')->assertOk()->assertInertia(fn ($page) => $page
            ->has('costCenters', 2)->where('entries.data.0.lines.1.cost_center_id', (string) $first->id));

        $payload['lines'][1]['id'] = $entry->lines()->where('account_id', $this->revenue->id)->sole()->id;
        $payload['lines'][1]['cost_center_id'] = $second->id;
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $line = $entry->lines()->where('account_id', $this->revenue->id)->sole();
        $this->assertSame((string) $second->id, $line->cost_center_id);

        $payload['lines'][1]['id'] = $line->id;
        $payload['lines'][1]['cost_center_id'] = null;
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $this->assertFalse($entry->lines()->whereNotNull('cost_center_id')->exists());
    }

    public function test_inactive_centre_can_be_retained_on_its_draft_line_but_cannot_be_assigned_again(): void
    {
        config(['features.analytical' => true]);
        $center = CostCenter::create(['organization_id' => $this->organization->id, 'code' => 'A', 'name' => 'Members']);
        $payload = $this->draftWithCenter($center);
        $this->actAsOrg()->post('/accounting/journal-entries', $payload)->assertSessionHas('success');
        $entry = JournalEntry::query()->sole();
        $url = '/accounting/journal-entries/'.$entry->id;
        $center->update(['is_active' => false]);
        $this->actAsOrg()->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->has('costCenters', 0)->where('entry.lines.1.cost_center.code', 'A'));

        $payload['lines'][1]['id'] = $entry->lines()->where('account_id', $this->revenue->id)->sole()->id;
        $payload['description'] = 'Edited description';
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $payload['lines'][1]['id'] = $entry->lines()->where('account_id', $this->revenue->id)->sole()->id;
        $payload['lines'][0]['cost_center_id'] = $center->id;
        $this->actAsOrg()->put($url, $payload)->assertSessionHasErrors('lines.0.cost_center_id');

        config(['features.analytical' => false]);
        $this->actAsOrg()->get($url)->assertInertia(fn ($page) => $page->missing('costCenters'));
        unset($payload['lines'][0]['cost_center_id'], $payload['lines'][1]['cost_center_id']);
        $this->actAsOrg()->put($url, $payload)->assertSessionHas('success');
        $this->assertSame((string) $center->id, $entry->lines()->where('account_id', $this->revenue->id)->sole()->cost_center_id);
    }

    public function test_manual_journal_rejects_cross_organisation_and_disabled_assignments(): void
    {
        config(['features.analytical' => true]);
        $foreign = CostCenter::create(['organization_id' => Organization::factory()->create()->id, 'code' => 'OTHER', 'name' => 'Other']);
        $this->actAsOrg()->post('/accounting/journal-entries', $this->draftWithCenter($foreign))
            ->assertSessionHasErrors('lines.1.cost_center_id');
        $local = CostCenter::create(['organization_id' => $this->organization->id, 'code' => 'LOCAL', 'name' => 'Local']);
        config(['features.analytical' => false]);
        $this->actAsOrg()->post('/accounting/journal-entries', $this->draftWithCenter($local))
            ->assertSessionHasErrors('lines.1.cost_center_id');
        $this->assertDatabaseCount('journal_entries', 0);
    }

    /** @return array<string, mixed> */
    private function draftWithCenter(CostCenter $center): array
    {
        return [
            'date' => '2026-03-15',
            'reference' => 'ANALYTICAL-DRAFT',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0.00'],
                ['account_id' => $this->revenue->id, 'debit' => '0.00', 'credit' => '100.00', 'cost_center_id' => $center->id],
            ],
        ];
    }

    public function test_store_rejects_unbalanced_entry(): void
    {
        $response = $this->actAsOrg()->from('/accounting/journal-entries/create')->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-UNBAL',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '50.00'],
            ],
        ]);

        $response->assertRedirect('/accounting/journal-entries/create');
        $response->assertSessionHas('error');
        $this->assertDatabaseMissing('journal_entries', ['reference' => 'JE-UNBAL']);
    }

    public function test_store_validates_account_belongs_to_organization(): void
    {
        $foreignOrg = Organization::factory()->create();
        $foreignAccount = Account::create([
            'organization_id' => $foreignOrg->id,
            'code' => '1999',
            'name' => 'Foreign',
            'type' => AccountType::Asset->value,
        ]);

        $response = $this->actAsOrg()->from('/accounting/journal-entries/create')->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $foreignAccount->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $response->assertSessionHasErrors('lines.0.account_id');
    }

    public function test_store_rejects_an_inactive_account(): void
    {
        $inactiveAccount = Account::create([
            'organization_id' => $this->organization->id,
            'code' => '1998',
            'name' => 'Inactive account',
            'type' => AccountType::Asset->value,
            'is_active' => false,
        ]);

        $response = $this->actAsOrg()->from('/accounting/journal-entries/create')->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $inactiveAccount->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $response->assertSessionHasErrors('lines.0.account_id');
    }

    public function test_destroy_deletes_draft_only(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-DEL',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $draft = JournalEntry::where('reference', 'JE-DEL')->firstOrFail();

        $response = $this->actAsOrg()->delete("/accounting/journal-entries/{$draft->id}");
        $response->assertRedirect('/accounting/journal-entries');
        $this->assertDatabaseMissing('journal_entries', ['id' => $draft->id]);
    }

    public function test_destroy_blocks_posted_entry(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-POSTED',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $entry = JournalEntry::where('reference', 'JE-POSTED')->firstOrFail();

        $response = $this->actAsOrg()->delete("/accounting/journal-entries/{$entry->id}");
        $response->assertForbidden();
        $this->assertDatabaseHas('journal_entries', ['id' => $entry->id]);
    }

    public function test_update_modifies_draft_entry(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-DRAFT-UPD',
            'description' => 'Original description',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $draft = JournalEntry::where('reference', 'JE-DRAFT-UPD')->firstOrFail();

        $response = $this->actAsOrg()->put("/accounting/journal-entries/{$draft->id}", [
            'date' => '2026-03-20',
            'reference' => 'JE-DRAFT-UPDATED',
            'description' => 'Modified description',
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '200.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '200.00'],
            ],
        ]);

        $response->assertRedirect('/accounting/journal-entries');
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $draft->id,
            'reference' => 'JE-DRAFT-UPDATED',
            'description' => 'Modified description',
            'date' => '2026-03-20',
        ]);

        $this->assertDatabaseHas('transaction_lines', [
            'journal_entry_id' => $draft->id,
            'account_id' => $this->bank->id,
            'debit' => '200.00',
        ]);
    }

    public function test_update_blocks_posted_entry(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-POSTED-UPD',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $entry = JournalEntry::where('reference', 'JE-POSTED-UPD')->firstOrFail();

        $response = $this->actAsOrg()->put("/accounting/journal-entries/{$entry->id}", [
            'date' => '2026-03-20',
            'reference' => 'JE-MODIFIED',
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '200.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '200.00'],
            ],
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->id,
            'reference' => 'JE-POSTED-UPD', // unchanged
        ]);
    }

    public function test_post_converts_draft_to_posted(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-TO-POST',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '150.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '150.00'],
            ],
        ]);

        $draft = JournalEntry::where('reference', 'JE-TO-POST')->firstOrFail();

        $response = $this->actAsOrg()->post("/accounting/journal-entries/{$draft->id}/post");

        $response->assertRedirect('/accounting/journal-entries');
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $draft->id,
            'is_posted' => true,
        ]);
    }

    public function test_post_blocks_already_posted_entry(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-ALREADY-POSTED',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $entry = JournalEntry::where('reference', 'JE-ALREADY-POSTED')->firstOrFail();

        $response = $this->actAsOrg()->post("/accounting/journal-entries/{$entry->id}/post");
        $response->assertForbidden();
    }

    public function test_reverse_creates_draft_reversal(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-TO-REVERSE',
            'description' => 'Original entry',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '300.00', 'credit' => '0', 'description' => 'Bank deposit'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '300.00', 'description' => 'Revenue earned'],
            ],
        ]);

        $original = JournalEntry::where('reference', 'JE-TO-REVERSE')->firstOrFail();

        $response = $this->actAsOrg()->post("/accounting/journal-entries/{$original->id}/reverse");

        $response->assertRedirect('/accounting/journal-entries');
        $response->assertSessionHas('success');

        // Reversal should exist as a DRAFT
        $this->assertDatabaseHas('journal_entries', [
            'reference' => 'REV-JE-TO-REVERSE',
            'is_posted' => false, // Key assertion: it's a draft
        ]);

        $reversal = JournalEntry::where('reference', 'REV-JE-TO-REVERSE')->firstOrFail();

        // Verify lines are swapped (debit ↔ credit)
        $this->assertDatabaseHas('transaction_lines', [
            'journal_entry_id' => $reversal->id,
            'account_id' => $this->bank->id,
            'debit' => '0',
            'credit' => '300.00',
        ]);

        $this->assertDatabaseHas('transaction_lines', [
            'journal_entry_id' => $reversal->id,
            'account_id' => $this->revenue->id,
            'debit' => '300.00',
            'credit' => '0',
        ]);

        // Original entry should remain unchanged
        $this->assertDatabaseHas('journal_entries', [
            'id' => $original->id,
            'reference' => 'JE-TO-REVERSE',
            'is_posted' => true,
        ]);
    }

    public function test_reverse_blocks_draft_entry(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-DRAFT-REV',
            'is_posted' => false,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $draft = JournalEntry::where('reference', 'JE-DRAFT-REV')->firstOrFail();

        $response = $this->actAsOrg()->post("/accounting/journal-entries/{$draft->id}/reverse");
        $response->assertForbidden();
    }

    public function test_reverse_prevents_duplicate_reversals(): void
    {
        $this->actAsOrg()->post('/accounting/journal-entries', [
            'date' => '2026-03-15',
            'reference' => 'JE-DOUBLE-REV',
            'is_posted' => true,
            'lines' => [
                ['account_id' => $this->bank->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $this->revenue->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ]);

        $entry = JournalEntry::where('reference', 'JE-DOUBLE-REV')->firstOrFail();

        // First reversal should succeed
        $this->actAsOrg()->post("/accounting/journal-entries/{$entry->id}/reverse");
        $this->assertDatabaseHas('journal_entries', ['reference' => 'REV-JE-DOUBLE-REV']);

        // Second reversal should fail (duplicate reference)
        $response = $this->actAsOrg()->post("/accounting/journal-entries/{$entry->id}/reverse");
        $response->assertSessionHas('error');
    }
}
