<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers for every response, operator console included.
 *
 * CSP is permissive-but-present: 'unsafe-inline' stays in script/style-src because
 * Livewire/Alpine inline scripts and x-data attributes need it today; the product's
 * own first-party integrations (Sentry browser SDK, Plausible, Pusher websockets)
 * are pre-seeded from config/security.php and env-overridable. Tightening to
 * nonces + dropping 'unsafe-inline' is a follow-up that must be tested against
 * every Livewire surface before landing.
 */
class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy());

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        $scriptExtra = trim((string) config('security.script_sources_extra'));
        $connectExtra = trim((string) config('security.connect_sources_extra'));
        $styleExtra = trim((string) config('security.style_sources_extra'));
        $imgExtra = trim((string) config('security.img_sources_extra'));

        $scriptSrc = "'self' 'unsafe-inline'".($scriptExtra !== '' ? ' '.$scriptExtra : '');
        $styleSrc = "'self' 'unsafe-inline'".($styleExtra !== '' ? ' '.$styleExtra : '');
        $imgSrc = "'self' data: blob:".($imgExtra !== '' ? ' '.$imgExtra : '');

        $connectSources = collect(explode(' ', $connectExtra))
            ->filter(fn ($source) => $source !== '')
            ->values();

        // Realtime websockets: same-origin is covered by 'self'; an explicit Pusher
        // host needs its own wss:// source.
        $pusherHost = trim((string) config('security.pusher_ws_host'));
        if ($pusherHost !== '') {
            $connectSources->push('wss://'.$pusherHost);
        }

        $connectSrc = "'self'".($connectSources->isNotEmpty() ? ' '.$connectSources->implode(' ') : '');

        return implode('; ', [
            "default-src 'self'",
            "script-src $scriptSrc",
            "style-src $styleSrc",
            "img-src $imgSrc",
            "font-src 'self' data:",
            "connect-src $connectSrc",
            "frame-src 'self'",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            // TLS-only for the selling surface; OFF for plain-HTTP self-hosted installs
            // where upgrading every subresource to https would break the console.
            ...(isCloud() ? ['upgrade-insecure-requests'] : []),
        ]);
    }
}
