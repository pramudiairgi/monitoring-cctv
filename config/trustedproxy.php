<?php

/*
|--------------------------------------------------------------------------
| Trusted Proxies
|--------------------------------------------------------------------------
|
| Leave TRUSTED_PROXIES empty when Nginx is the public edge: Nginx passes
| the real client IP to PHP-FPM directly, so forwarded headers must not be
| trusted. Only set comma-separated proxy IPs/CIDRs when a host reverse proxy
| or load balancer sits in front of the Docker stack and overwrites the
| X-Forwarded-* headers.
|
*/

$trustedProxies = trim((string) env('TRUSTED_PROXIES', ''));

if ($trustedProxies === '') {
    $proxies = [];
} elseif ($trustedProxies === '*' || $trustedProxies === '**') {
    $proxies = $trustedProxies;
} else {
    $proxies = array_values(array_filter(
        array_map('trim', explode(',', $trustedProxies)),
        static fn (string $proxy): bool => $proxy !== '',
    ));
}

return [
    'proxies' => $proxies,
];
