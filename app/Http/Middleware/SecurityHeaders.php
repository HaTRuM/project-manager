<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers for every web response.
 *
 * The CSP deliberately has no script-src yet: plans are rendered in srcdoc
 * iframes, which inherit this policy and rely on inline scripts. Markdown is
 * sanitised with DOMPurify, and raw plan HTML is served with its own
 * `sandbox` policy (PlanRawController). Responses that already set a CSP
 * keep theirs.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff', false);
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $headers->set('X-Frame-Options', 'SAMEORIGIN', false);
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()', false);

        if (! $headers->has('Content-Security-Policy')) {
            $headers->set(
                'Content-Security-Policy',
                // img-src: markdown from anonymous widget tickets and client
                // comments may embed images; external ones would tell their
                // author when and from where a member opened the ticket.
                "frame-ancestors 'self'; object-src 'none'; base-uri 'self'; img-src 'self' data: blob:",
            );
        }

        if ($request->isSecure() && app()->isProduction()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }

        return $response;
    }
}
