<?php

namespace Tests\Feature\Organizations;

use App\Domains\Banking\Models\BankAccount;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\DTOs\InvoicePdfPreview;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Enums\InvoiceType;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class InvoiceBrandingSettingTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    public function test_branding_is_shown_by_default(): void
    {
        $this->setUpOrganization();

        $this->assertTrue($this->organization->fresh()->invoice_show_branding);
    }

    public function test_branding_can_be_turned_off_and_on(): void
    {
        $this->setUpOrganization();

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_show_branding' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->organization->fresh()->invoice_show_branding);

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_show_branding' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->organization->fresh()->invoice_show_branding);
    }

    public function test_saving_texts_without_the_flag_keeps_the_setting(): void
    {
        $this->setUpOrganization();
        $this->organization->update(['invoice_show_branding' => false]);

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_footer_text' => 'Thanks'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->organization->fresh()->invoice_show_branding);
    }

    public function test_partial_settings_updates_keep_omitted_texts_and_clear_explicit_nulls(): void
    {
        $this->setUpOrganization();
        $this->organization->update([
            'invoice_header_text' => 'Invoice header',
            'invoice_footer_text' => 'Invoice footer',
            'default_invoice_notes' => 'Invoice notes',
        ]);

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_show_branding' => false])
            ->assertSessionHasNoErrors();
        $organization = $this->organization->fresh();
        $this->assertSame('Invoice header', $organization->invoice_header_text);
        $this->assertSame('Invoice footer', $organization->invoice_footer_text);
        $this->assertSame('Invoice notes', $organization->default_invoice_notes);

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_footer_text' => null])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->organization->fresh()->invoice_footer_text);
    }

    public function test_template_and_contact_details_are_saved(): void
    {
        $this->setUpOrganization();

        $this->actAsOrg()->put(route('settings.invoice'), [
            'invoice_pdf_template' => 'letter',
            'phone' => '041 000 00 00',
            'website' => 'www.example.ch',
        ])->assertSessionHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertSame(InvoicePdfTemplate::Letter, $organization->invoice_pdf_template);
        $this->assertSame('041 000 00 00', $organization->phone);
        $this->assertSame('www.example.ch', $organization->website);

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_template' => 'fancy'])
            ->assertSessionHasErrors('invoice_pdf_template');
    }

    public function test_pdf_layout_is_validated_and_saved_per_organization(): void
    {
        $this->setUpOrganization();
        $layout = [
            'show_logo' => false, 'show_sender_name' => false, 'show_contact' => true, 'show_references' => false,
            'show_header' => true, 'show_footer' => true, 'title_size' => 18,
            'address_size' => 10, 'text_size' => 9, 'logo_x' => 15, 'logo_y' => 15,
            'logo_width' => 90, 'sender_x' => 50, 'sender_y' => 35,
            'recipient_x' => 125, 'recipient_y' => 55,
        ];
        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasNoErrors();
        $this->assertSame($layout, $this->organization->fresh()->invoice_pdf_layout);

        $layout['show_sender_name'] = 'invalid';
        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasErrors('invoice_pdf_layout.show_sender_name');
        $layout['show_sender_name'] = false;

        $layout['logo_width'] = 91;
        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasErrors('invoice_pdf_layout.logo_width');
        $layout['logo_width'] = 90;
        $layout['sender_x'] = 101;
        $this->actAsOrg()->postJson(route('settings.invoice.preview'), ['invoice_pdf_layout' => $layout])
            ->assertUnprocessable()->assertJsonValidationErrors('invoice_pdf_layout.sender_x');
        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasErrors('invoice_pdf_layout.sender_x');
        $layout['sender_x'] = 50;

        $layout['recipient_x'] = 200;
        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasErrors('invoice_pdf_layout.recipient_x');
        $this->assertSame(125, $this->organization->fresh()->invoice_pdf_layout['recipient_x']);
    }

    public function test_pdf_layout_flags_from_form_posts_are_stored_as_booleans(): void
    {
        $this->setUpOrganization();
        $layout = [
            'show_logo' => '0', 'show_sender_name' => '1', 'show_contact' => '0', 'show_references' => '1',
            'show_header' => '1', 'show_footer' => '0', 'title_size' => 16, 'text_size' => 8,
            'logo_x' => 15, 'logo_y' => 15, 'sender_x' => 15, 'recipient_x' => 120, 'recipient_y' => 50,
        ];

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_pdf_layout' => $layout])->assertSessionHasNoErrors();

        $stored = $this->organization->fresh()->invoice_pdf_layout;
        $this->assertFalse($stored['show_logo']);
        $this->assertTrue($stored['show_sender_name']);
        $this->assertFalse($stored['show_footer']);
    }

    public function test_settings_permission_does_not_grant_access_to_invoice_contents(): void
    {
        $this->setUpOrganization();
        $this->actAsOrg()->get(route('settings'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canPreviewInvoice', true));
        $this->user->syncRoles([]);
        $this->user->givePermissionTo(Permission::OrganizationEdit);
        Invoice::factory()->sent()->create(['organization_id' => $this->organization->id]);
        $this->mock(GenerateQrInvoicePdfAction::class)->shouldNotReceive('preview');

        $this->actAsOrg()->put(route('settings.invoice'), ['invoice_show_branding' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->organization->fresh()->invoice_show_branding);
        $this->actAsOrg()->get(route('settings'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canPreviewInvoice', false));
        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])->assertForbidden();
    }

    public function test_preview_does_not_use_another_organizations_invoice(): void
    {
        $this->setUpOrganization();
        Invoice::factory()->sent()->create(['organization_id' => Organization::factory()->create()->id]);
        $this->mock(GenerateQrInvoicePdfAction::class)->shouldNotReceive('preview');

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])->assertNotFound();
    }

    public function test_preview_without_any_invoice_returns_not_found(): void
    {
        $this->setUpOrganization();

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])->assertNotFound();
    }

    public function test_preview_uses_unsaved_settings_without_changing_an_issued_invoice(): void
    {
        $this->setUpOrganization();
        $invoice = Invoice::factory()->sent()->create(['organization_id' => $this->organization->id]);
        $this->mock(GenerateQrInvoicePdfAction::class)
            ->shouldReceive('preview')
            ->once()
            ->withArgs(fn (Invoice $preview, Organization $organization): bool => $preview->id === $invoice->id
                && $preview->status === InvoiceStatus::Sent
                && $organization->invoice_header_text === 'Preview only')
            ->andReturn(new InvoicePdfPreview('%PDF-preview'));

        $this->actAsOrg()->post(route('settings.invoice.preview'), ['invoice_header_text' => 'Preview only'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Invoice-Layout-Overlaps', '[]');
        $this->assertSame(InvoiceStatus::Sent, $invoice->fresh()->status);
        $this->assertNull($this->organization->fresh()->invoice_header_text);
    }

    public function test_preview_explains_invalid_qr_data(): void
    {
        $this->setUpOrganization();
        Invoice::factory()->create(['organization_id' => $this->organization->id]);
        $this->mock(GenerateQrInvoicePdfAction::class)->shouldReceive('preview')
            ->once()->andThrow(new QrBillValidationException(['creditor.postalCode: missing']));

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])
            ->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'creditor.postalCode'));
    }

    public function test_preview_falls_back_to_an_older_invoice_when_the_newest_cannot_render(): void
    {
        $this->setUpOrganization();
        $older = Invoice::factory()->create(['organization_id' => $this->organization->id, 'created_at' => now()->subDay()]);
        $newest = Invoice::factory()->create(['organization_id' => $this->organization->id]);
        $this->mock(GenerateQrInvoicePdfAction::class, function (MockInterface $mock) use ($newest, $older): void {
            $mock->shouldReceive('preview')->once()
                ->withArgs(fn (Invoice $invoice): bool => $invoice->id === $newest->id)
                ->andThrow(new QrBillValidationException(['ultimateDebtor.postalCode: missing']));
            $mock->shouldReceive('preview')->once()
                ->withArgs(fn (Invoice $invoice): bool => $invoice->id === $older->id)
                ->andReturn(new InvoicePdfPreview('%PDF-older', [['logo', 'title']]));
        });

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])
            ->assertOk()->assertHeader('X-Invoice-Layout-Overlaps', '[["logo","title"]]');
    }

    public function test_preview_of_a_qr_iban_draft_does_not_save_a_qr_reference(): void
    {
        $this->setUpQrBillOrganization();
        $draft = $this->qrInvoice(['status' => InvoiceStatus::Draft, 'qr_reference' => null, 'qr_type' => null]);

        $response = $this->actAsOrg()->postJson(route('settings.invoice.preview'), []);

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
        $reloaded = Invoice::query()->findOrFail($draft->id);
        $this->assertNull($reloaded->qr_reference);
        $this->assertNull($reloaded->qr_type);
        $this->assertSame(InvoiceStatus::Draft, $reloaded->status);
    }

    public function test_preview_skips_a_newer_credit_note_and_renders_an_invoice(): void
    {
        $this->setUpQrBillOrganization();
        $invoice = $this->qrInvoice(['number' => 'INV-PREVIEW-1', 'created_at' => now()->subDay()]);
        $this->qrInvoice(['number' => 'CN-PREVIEW-1', 'type' => InvoiceType::CreditNote, 'subtotal' => '-100.00', 'total' => '-100.00']);

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNull($invoice->fresh()->qr_reference);
    }

    public function test_preview_without_a_renderable_invoice_returns_not_found(): void
    {
        $this->setUpQrBillOrganization();
        $this->qrInvoice(['type' => InvoiceType::CreditNote, 'subtotal' => '-100.00', 'total' => '-100.00']);

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])->assertNotFound();
    }

    public function test_preview_reports_overlapping_header_elements(): void
    {
        $this->setUpQrBillOrganization();
        $this->qrInvoice();
        $layout = [
            'show_logo' => true, 'show_sender_name' => true, 'show_contact' => true, 'show_references' => true,
            'show_header' => true, 'show_footer' => true, 'title_size' => 16, 'text_size' => 8,
            'logo_x' => 15, 'logo_y' => 15, 'sender_x' => 100, 'sender_y' => 50,
            'recipient_x' => 105, 'recipient_y' => 50,
        ];

        $response = $this->actAsOrg()->postJson(route('settings.invoice.preview'), [
            'invoice_pdf_template' => 'modern',
            'invoice_pdf_layout' => $layout,
        ]);

        $response->assertOk();
        $this->assertContains(['sender', 'recipient'], json_decode((string) $response->headers->get('X-Invoice-Layout-Overlaps'), true));
    }

    /** Organization with a complete address and a QR-IBAN account, so real QR bills validate. */
    private function setUpQrBillOrganization(): void
    {
        $this->setUpOrganization();
        $this->organization->update([
            'name' => 'Preview GmbH',
            'legal_name' => 'Preview GmbH',
            'address' => 'Bahnhofstrasse 1',
            'postal_code' => '8001',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);
        BankAccount::create([
            'organization_id' => $this->organization->id,
            'name' => 'QR-Bill account',
            'currency' => 'CHF',
            'qr_iban' => 'CH4431999123000889012',
            'is_default_for_invoicing' => true,
            'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function qrInvoice(array $attributes = []): Invoice
    {
        $customer = Contact::create([
            'organization_id' => $this->organization->id,
            'name' => 'Client AG',
            'address' => 'Lagerstrasse 5',
            'postal_code' => '8004',
            'city' => 'Zürich',
            'country' => 'CH',
        ]);

        return Invoice::factory()->create([
            'organization_id' => $this->organization->id,
            'customer_id' => $customer->id,
            'status' => InvoiceStatus::Sent,
            'issue_date' => '2026-01-15',
            'due_date' => '2026-02-15',
            'subtotal' => '100.00',
            'vat_amount' => '0.00',
            'total' => '100.00',
            'qr_reference' => null,
            'qr_type' => null,
            ...$attributes,
        ]);
    }
}
