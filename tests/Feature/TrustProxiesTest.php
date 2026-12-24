<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    public function test_spoofed_forwarded_headers_are_ignored_when_no_proxy_is_trusted(): void
    {
        config(['trustedproxy.proxies' => []]);

        $request = Request::create('/probe', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
            'HTTP_X_FORWARDED_HOST' => 'spoofed.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        $response = (new TrustProxies)->handle($request, fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'host' => $request->getHost(),
            'secure' => $request->isSecure(),
        ]));

        $this->assertSame([
            'ip' => '203.0.113.50',
            'host' => 'localhost',
            'secure' => false,
        ], $response->getData(true));
    }

    public function test_forwarded_headers_are_honored_only_from_configured_proxies(): void
    {
        config(['trustedproxy.proxies' => ['203.0.113.1']]);

        $request = Request::create('/probe', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
            'HTTP_X_FORWARDED_HOST' => 'live.polisihebat.org',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        $response = (new TrustProxies)->handle($request, fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'host' => $request->getHost(),
            'secure' => $request->isSecure(),
        ]));

        $this->assertSame([
            'ip' => '198.51.100.7',
            'host' => 'live.polisihebat.org',
            'secure' => true,
        ], $response->getData(true));
    }
}
