<?php

namespace Tests\Feature\Contacts;

use App\Domains\Contacts\Models\Contact;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class ContactCustomerNumberTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
    }

    private function contact(?string $number, string $name = 'Existing customer'): Contact
    {
        return Contact::factory()->for($this->organization)->create(['name' => $name, 'customer_number' => $number]);
    }

    public function test_number_is_optional_trimmed_and_keeps_leading_zeros(): void
    {
        $this->actAsOrg()->postJson('/contacts', ['name' => 'Without number', 'country' => 'CH', 'currency' => 'CHF'])->assertCreated();
        $this->actAsOrg()->postJson('/contacts', ['name' => 'Also without number', 'customer_number' => '', 'country' => 'CH', 'currency' => 'CHF'])->assertCreated();
        $this->actAsOrg()->postJson('/contacts', ['name' => 'Numbered', 'customer_number' => ' 0042 ', 'country' => 'CH', 'currency' => 'CHF'])
            ->assertCreated()
            ->assertJsonPath('contact.customer_number', '0042');
    }

    public function test_duplicate_is_rejected_regardless_of_case(): void
    {
        $this->contact('B-117');

        foreach (['B-117', 'b-117'] as $number) {
            $this->actAsOrg()->postJson('/contacts', ['name' => 'Duplicate', 'customer_number' => $number])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer_number' => __('app.customer_number_taken')]);
        }
        $this->assertDatabaseMissing('contacts', ['name' => 'Duplicate']);
    }

    public function test_database_rejects_a_duplicate_that_bypasses_validation(): void
    {
        $this->contact('B-117');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->contact('b-117');
    }

    public function test_deleted_contact_keeps_its_number(): void
    {
        $this->contact('0042')->delete();

        $this->actAsOrg()->postJson('/contacts', ['name' => 'Duplicate', 'customer_number' => '0042'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_number' => __('app.customer_number_taken_by_deleted_contact')]);
    }

    public function test_another_organization_can_use_the_same_number(): void
    {
        Contact::factory()->for(Organization::factory()->create())->create(['customer_number' => '0042']);

        $this->actAsOrg()->postJson('/contacts', ['name' => 'Own customer', 'customer_number' => '0042', 'country' => 'CH', 'currency' => 'CHF'])->assertCreated();
    }

    public function test_edit_keeps_changes_and_clears_the_number(): void
    {
        $contact = $this->contact('0042');
        $this->contact('0043', 'Other customer');
        $url = "/contacts/{$contact->uuid}";

        $this->actAsOrg()->put($url, ['name' => 'Renamed', 'customer_number' => '0042'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $contact->refresh()->name);

        $this->actAsOrg()->put($url, ['name' => 'Renamed', 'customer_number' => '0043'])->assertSessionHasErrors('customer_number');

        $this->actAsOrg()->put($url, ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->assertSame('0042', $contact->refresh()->customer_number);

        $this->actAsOrg()->put($url, ['name' => 'Renamed', 'customer_number' => ''])->assertSessionHasNoErrors();
        $this->assertNull($contact->refresh()->customer_number);
    }

    public function test_contacts_can_be_searched_and_sorted_by_number(): void
    {
        $this->contact('0043', 'Alpha');
        $this->contact('0042', 'Beta');

        $names = fn (string $query): array => array_column(
            $this->actAsOrg()->get('/contacts?'.$query)->assertOk()->viewData('page')['props']['contacts']['data'],
            'name',
        );

        $this->assertSame(['Beta'], $names('search=0042'));
        $this->assertSame(['Beta', 'Alpha'], $names('sort=customer_number&direction=asc'));
    }

    public function test_invoice_copy_contains_the_number_only_when_there_is_one(): void
    {
        $this->assertSame('0042', $this->contact('0042')->toInvoiceSnapshot()['customer_number']);
        $this->assertArrayNotHasKey('customer_number', $this->contact(null)->toInvoiceSnapshot());
    }
}
