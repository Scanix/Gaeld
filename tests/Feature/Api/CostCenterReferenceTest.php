<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Api\Enums\TokenType;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Security\SecurityTestCase;

class CostCenterReferenceTest extends SecurityTestCase
{
    public static function tokenTypes(): array
    {
        return [[TokenType::Personal], [TokenType::Organization]];
    }

    #[DataProvider('tokenTypes')]
    public function test_only_active_own_centres_are_listed_with_assignable_ids(TokenType $type): void
    {
        config(['features.analytical' => true, 'features.api_access' => true]);
        $current = app(CurrentOrganization::class);
        $current->set($this->orgB);
        CostCenter::create(['code' => 'OTHER', 'name' => 'Private']);
        $current->set($this->orgA);
        CostCenter::create(['code' => 'B', 'name' => 'Public sales']);
        CostCenter::create(['code' => 'OLD', 'name' => 'Retired', 'is_active' => false]);
        $center = CostCenter::create(['code' => 'A', 'name' => 'Members']);

        $token = $this->ownerA->createToken('centres', [Permission::AccountingView->value]);
        $token->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);
        $this->withToken($token->plainTextToken)->getJson('/api/v1/cost-centers?per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data', [['id' => (string) $center->id, 'code' => 'A', 'name' => 'Members']]);
        $this->getJson('/api/v1/cost-centers?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.code', 'B');
        $this->getJson('/api/v1/cost-centers?per_page=101')->assertUnprocessable();
        config(['features.analytical' => false]);
        $this->getJson('/api/v1/cost-centers')->assertForbidden();

        config(['features.analytical' => true]);
        Auth::forgetGuards();
        $limited = $this->ownerA->createToken('contacts', [Permission::ContactsView->value]);
        $limited->accessToken->update(['organization_id' => $this->orgA->id, 'type' => $type]);
        $this->withToken($limited->plainTextToken)->getJson('/api/v1/cost-centers')->assertForbidden();
    }
}
