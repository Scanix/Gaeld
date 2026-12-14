<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class AddSecurityHeadersTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    public function test_csp_frame_src_allows_same_origin_and_required_external_domains(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $response->assertJsonPath('status', 'healthy');
        $response->assertJsonStructure(['status', 'checks']);
        $response->assertDontSee('cdn.jsdelivr.net');
        $response->assertHeader('Content-Security-Policy');

        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString(
            "frame-src 'self' blob: https://js.stripe.com https://hooks.stripe.com https://docs.gaeld.ch https://hcaptcha.com https://*.hcaptcha.com",
            $csp,
        );
    }

    public function test_invoice_preview_blobs_are_allowed_after_navigation_from_dashboard(): void
    {
        $this->setUpOrganization();

        $settingsCsp = (string) $this->actAsOrg()->get(route('settings'))->headers->get('Content-Security-Policy');
        $dashboardCsp = (string) $this->actAsOrg()->get(route('dashboard'))->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-src 'self' blob:", $settingsCsp);
        $this->assertStringContainsString("frame-src 'self' blob:", $dashboardCsp);
    }
}
