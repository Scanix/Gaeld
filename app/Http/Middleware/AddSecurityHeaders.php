<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Generate a per-request CSP nonce before the response is built so that
        // Blade templates can embed it via app('csp-nonce').
        $nonce = base64_encode(random_bytes(16));
        app()->instance('csp-nonce', $nonce);

        $response = $next($request);

        $response->headers->remove('X-Powered-By');

        if (! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=63072000; includeSubDomains; preload');
        }

        if (! $response->headers->has('X-Frame-Options')) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        if (! $response->headers->has('X-Content-Type-Options')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        if (! $response->headers->has('Permissions-Policy')) {
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        }

        if (! $response->headers->has('Content-Security-Policy')) {
            // Horizon uses fonts.bunny.net (not Google Fonts) and Vue requires unsafe-eval.
            $isHorizon = $request->is('horizon') || $request->is('horizon/*');
            $scriptSrc = $isHorizon
                ? "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://js.stripe.com https://www.googletagmanager.com https://hcaptcha.com https://*.hcaptcha.com"
                : "script-src 'self' 'nonce-{$nonce}' https://js.stripe.com https://www.googletagmanager.com https://hcaptcha.com https://*.hcaptcha.com";

            $adsImageSources = '';
            $adsConnectSources = '';
            $adsFrameSources = '';
            if ($request->is('conversions/confirm')) {
                $scriptSrc .= ' https://www.googleadservices.com https://www.google.com';
                $adsImageSources = ' https://www.googleadservices.com https://googleads.g.doubleclick.net https://pagead2.googlesyndication.com https://www.google.com https://www.google.ch';
                $adsConnectSources = $adsImageSources.' https://www.googletagmanager.com https://ad.doubleclick.net';
                $adsFrameSources = ' https://www.googletagmanager.com';
            }

            $response->headers->set(
                'Content-Security-Policy',
                implode('; ', [
                    "default-src 'self'",
                    $scriptSrc,
                    "style-src 'self' 'unsafe-inline' https://tagmanager.google.com https://fonts.googleapis.com https://fonts.bunny.net https://hcaptcha.com https://*.hcaptcha.com",
                    "img-src 'self' data: blob: https://www.googletagmanager.com https://www.google-analytics.com https://*.google-analytics.com https://*.googletagmanager.com https://hcaptcha.com https://*.hcaptcha.com".$adsImageSources,
                    "font-src 'self' https://fonts.gstatic.com https://fonts.bunny.net",
                    "connect-src 'self' https://api.stripe.com https://www.google-analytics.com https://*.google-analytics.com https://*.analytics.google.com https://region1.google-analytics.com https://hcaptcha.com https://*.hcaptcha.com".$adsConnectSources,
                    "frame-src 'self' blob: https://js.stripe.com https://hooks.stripe.com https://docs.gaeld.ch https://hcaptcha.com https://*.hcaptcha.com".$adsFrameSources,
                    "frame-ancestors 'self'",
                ]),
            );
        }

        return $response;
    }
}
