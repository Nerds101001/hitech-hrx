<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SECURITY (2026-11-10 audit fix): the app sits behind Hostinger's CDN /
 * reverse proxy, but nothing ever told Laravel's own TrustProxies middleware
 * (which runs later in the same stack — it ships as part of the framework's
 * default global middleware) which proxy to actually believe. Without that,
 * every request's $request->ip() is the proxy's own address, not the real
 * visitor's — which breaks every IP-keyed rate limiter (including the
 * 'login' brute-force limiter), makes every logged IP in AuthLog useless,
 * and means isSecure() (so the HSTS header) never reflects the real scheme.
 *
 * TUNNEL_ACCESS_PASSWORD's TunnelAccessGate (registered one line above this
 * in bootstrap/app.php) already proved the fix for this exact problem: call
 * TrustProxies::at() from inside a middleware's handle(), which runs at
 * request time, after .env has loaded — never from inside the
 * ->withMiddleware() closure in bootstrap/app.php itself, which runs too
 * early for env() to see real values.
 *
 * Set TRUSTED_PROXIES in .env to a comma-separated list of the actual
 * proxy IP(s)/CIDR(s) your host puts in front of the app (confirm this
 * with Hostinger / your CDN's documentation — do not guess). Left unset,
 * this does nothing, which is exactly today's behaviour, so deploying this
 * class is safe on its own; the fix only takes effect once that env var is
 * filled in. Never set it to '*' — that lets any client forge its own
 * X-Forwarded-For and defeats every IP-based control in the app.
 */
class ConfigureTrustedProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) env('TRUSTED_PROXIES', '');
        $proxies = array_values(array_filter(array_map('trim', explode(',', $raw))));

        if ($proxies !== []) {
            TrustProxies::at($proxies);
            TrustProxies::withHeaders(
                Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
            );
        }

        return $next($request);
    }
}
