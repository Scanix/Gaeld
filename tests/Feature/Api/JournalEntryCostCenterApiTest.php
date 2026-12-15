<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\CostCenter;
use Inertia\Testing\AssertableInertia;
use Tests\Security\SecurityTestCase;

class JournalEntryCostCenterApiTest extends SecurityTestCase
{
    private string $token;

    private Account $revenue;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.analytical' => true]);
        $this->orgA->update(['enabled_modules' => ['analytical' => true]]);
        $this->ownerA->update(['onboarding_completed_at' => now()]);
        $this->token = $this->createApiToken($this->ownerA, $this->orgA);
        Account::create(['organization_id' => $this->orgA->id, 'code' => '1020', 'name' => 'Bank', 'type' => AccountType::Asset->value]);
        $this->revenue = Account::create(['organization_id' => $this->orgA->id, 'code' => '3000', 'name' => 'Revenue', 'type' => AccountType::Revenue->value]);
    }

    public function test_journal_lines_feed_the_report_and_reverse_the_original_inactive_centre(): void
    {
        $members = $this->centre('MEM');
        $guests = $this->centre('EXT');

        $draft = $this->api()->postJson('/api/v1/journal-entries', $this->entry('J-MEM', '500.00', $members, 'draft'))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame(0, $this->total());
        $this->api()->postJson("/api/v1/journal-entries/{$draft}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $direct = $this->api()->postJson('/api/v1/journal-entries', $this->entry('J-EXT', '200.00', $guests))
            ->assertCreated()->assertJsonPath('data.status', 'posted')->json('data.id');

        $this->assertSame([500, 200, 700], [$this->total($members), $this->total($guests), $this->total()]);
        $this->web()->put('/accounting/cost-centers/'.$members->id, [
            'code' => $members->code, 'name' => $members->name, 'is_active' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($members->refresh()->is_active);
        $reversal = $this->api()->postJson("/api/v1/journal-entries/{$draft}/reverse", ['description' => 'Reverse members'])
            ->assertOk()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame([500, 200, 700], [$this->total($members), $this->total($guests), $this->total()]);
        $this->api()->postJson("/api/v1/journal-entries/{$reversal}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame([0, 200, 200], [$this->total($members), $this->total($guests), $this->total()]);

        foreach ([$draft => $members, $direct => $guests, $reversal => $members] as $id => $center) {
            $this->assertDatabaseHas('transaction_lines', [
                'journal_entry_id' => $id,
                'account_id' => $this->revenue->id,
                'cost_center_id' => (string) $center->id,
            ]);
            $lines = collect($this->api()->getJson("/api/v1/journal-entries/{$id}")->assertOk()->json('data.lines'));
            $this->assertSame((string) $center->id, $lines->sole('account_code', '3000')['cost_center_id']);
            $this->assertArrayNotHasKey('cost_center_id', $lines->sole('account_code', '1020'));
        }
    }

    public function test_authorized_replay_keeps_the_same_allocation_and_refuses_a_changed_centre(): void
    {
        $first = $this->centre('MEM');
        $second = $this->centre('EXT');
        $payload = $this->entry('J-REPLAY', '125.00', $first);
        $payload['lines'][1]['cost_center_id'] = (string) $first->id;

        $response = $this->api()->withHeader('Idempotency-Key', 'J-CENTER')->postJson('/api/v1/journal-entries', $payload);
        $response->assertCreated()->assertJsonFragment(['cost_center_id' => (string) $first->id]);
        $this->api()->postJson('/api/v1/journal-entries', $payload)
            ->assertCreated()->assertJsonPath('data.id', $response->json('data.id'))
            ->assertJsonFragment(['cost_center_id' => (string) $first->id]);

        $payload['lines'][1]['cost_center_id'] = (string) $second->id;
        $this->api()->postJson('/api/v1/journal-entries', $payload)
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_inactive_and_foreign_centres_cannot_be_assigned(): void
    {
        $inactive = $this->centre('OFF', active: false);
        $foreign = $this->centre('FOREIGN', foreign: true);
        foreach ([$inactive, $foreign] as $centre) {
            $this->api()->postJson('/api/v1/journal-entries', $this->entry($centre->code, '100.00', $centre))
                ->assertUnprocessable()->assertJsonValidationErrors('lines.1.cost_center_id');
        }
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_disabled_analytics_blocks_new_assignments_but_not_ordinary_entries(): void
    {
        $centre = $this->centre('MEM');
        config(['features.analytical' => false]);
        $this->api()->postJson('/api/v1/journal-entries', $this->entry('PLAIN', '100.00', null))->assertCreated();
        $response = $this->api()->postJson('/api/v1/journal-entries', $this->entry('BLOCKED', '100.00', $centre));
        $response->assertUnprocessable()->assertJsonValidationErrors('lines.1.cost_center_id');
        $this->assertDatabaseCount('journal_entries', 1);
    }

    private function api(): static
    {
        auth()->forgetGuards();
        auth()->shouldUse('web');

        return $this->flushSession()->withToken($this->token);
    }

    private function web(): static
    {
        auth()->forgetGuards();

        return $this->withoutToken()->actingAs($this->ownerA, 'web')->withSession(['current_organization_id' => $this->orgA->id]);
    }

    private function centre(string $code, bool $active = true, bool $foreign = false): CostCenter
    {
        return CostCenter::create([
            'organization_id' => ($foreign ? $this->orgB : $this->orgA)->id,
            'code' => $code, 'name' => $code, 'is_active' => $active,
        ]);
    }

    private function total(?CostCenter $centre = null): int
    {
        $url = '/accounting/analytical-report?from='.today()->subDay()->toDateString().'&to='.today()->addDay()->toDateString();
        $response = $this->web()->get($url.($centre ? '&cost_center_id='.$centre->id : ''))->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Reports/AnalyticalReport')
            ->where('filters.cost_center_id', $centre ? (string) $centre->id : null)
            ->has('report.total_revenue')
        );

        $amount = $response->viewData('page')['props']['report']['total_revenue'];
        $this->assertIsNumeric($amount);
        $this->assertSame((float) (int) $amount, (float) $amount);

        return (int) $amount;
    }

    /** @return array<string, mixed> */
    private function entry(string $reference, string $amount, ?CostCenter $centre, string $status = 'posted'): array
    {
        $revenue = ['account_code' => '3000', 'debit' => '0.00', 'credit' => $amount];
        if ($centre) {
            $revenue['cost_center_id'] = $centre->id;
        }

        return [
            'date' => now()->toDateString(), 'reference' => $reference, 'description' => $reference, 'status' => $status,
            'lines' => [
                ['account_code' => '1020', 'debit' => $amount, 'credit' => '0.00'],
                $revenue,
            ],
        ];
    }
}
