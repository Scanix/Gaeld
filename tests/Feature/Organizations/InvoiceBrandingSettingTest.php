<?php

namespace Tests\Feature\Organizations;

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
}
