<?php

use App\Http\Middleware\AddSecurityHeaders;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

test('security headers middleware sets the full baseline', function () {
    // Selling mode (cloud): upgrades insecure requests; self-hosted plain-HTTP stays off.
    config(['constants.xlaunch.self_hosted' => false]);
    config([
        'security.script_sources_extra' => 'https://js.sentry-cdn.com https://analytics.projectxprotocol.dev',
        'security.connect_sources_extra' => 'https://analytics.projectxprotocol.dev https://*.ingest.sentry.io',
        'security.style_sources_extra' => '',
        'security.pusher_ws_host' => 'pusher.example.test',
        'security.img_sources_extra' => 'https://www.vultr.com',
    ]);

    $middleware = new AddSecurityHeaders;
    $request = Request::create('/probe', 'GET');

    $response = $middleware->handle($request, function () {
        return response('ok', 200);
    });

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
    expect($response->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN');
    expect($response->headers->has('Permissions-Policy'))->toBeTrue();

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'self'");
    expect($csp)->toContain("frame-ancestors 'self'");
    expect($csp)->toContain("form-action 'self'");
    expect($csp)->toContain('upgrade-insecure-requests');
    expect($csp)->toContain("object-src 'none'");
    // The product's own first-party integrations ship pre-seeded so the console
    // keeps working (Sentry SDK, Plausible, Pusher websockets).
    expect($csp)->toContain('https://js.sentry-cdn.com');
    expect($csp)->toContain('https://analytics.projectxprotocol.dev');
    expect($csp)->toContain('wss://pusher.example.test');
});

test('security headers apply to an existing response object', function () {
    $middleware = new AddSecurityHeaders;
    $request = Request::create('/probe', 'GET');

    $response = $middleware->handle($request, function () {
        return new Response('existing', 200);
    });

    expect($response->headers->has('Content-Security-Policy'))->toBeTrue();
});
