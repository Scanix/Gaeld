<?php

namespace Tests\Feature\Organizations;

use App\Domains\Invoicing\Actions\GenerateQrInvoicePdfAction;
use App\Domains\Invoicing\Enums\InvoicePdfTemplate;
use App\Domains\Invoicing\Enums\InvoiceStatus;
use App\Domains\Invoicing\Exceptions\QrBillValidationException;
use App\Domains\Invoicing\Models\Invoice;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Invoice $preview, Organization $organization, string $locale, bool $preserve): bool => $preview->id === $invoice->id
                && $preview->status === InvoiceStatus::Sent
                && $organization->invoice_header_text === 'Preview only' && ! $preserve)
            ->andReturn('%PDF-preview');

        $this->actAsOrg()->post(route('settings.invoice.preview'), ['invoice_header_text' => 'Preview only'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(InvoiceStatus::Sent, $invoice->fresh()->status);
        $this->assertNull($this->organization->fresh()->invoice_header_text);
    }

    public function test_preview_explains_invalid_qr_data(): void
    {
        $this->setUpOrganization();
        Invoice::factory()->create(['organization_id' => $this->organization->id]);
        $this->mock(GenerateQrInvoicePdfAction::class)->shouldReceive('execute')
            ->once()->andThrow(new QrBillValidationException(['creditor.postalCode: missing']));

        $this->actAsOrg()->postJson(route('settings.invoice.preview'), [])
            ->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'creditor.postalCode'));
    }
}
