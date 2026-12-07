<?php

namespace Tests\Unit;

use App\Rules\PublicHttpUrl;
use Tests\TestCase;

class PublicHttpUrlTest extends TestCase
{
    private function asLocal(): void
    {
        $this->app['env'] = 'local';
    }

    private function asProduction(): void
    {
        $this->app['env'] = 'production';
    }

    public function test_local_environment_allows_loopback_url(): void
    {
        $this->asLocal();

        $this->assertTrue(
            PublicHttpUrl::isAllowed('http://127.0.0.1:8888/live/test/index.m3u8')
        );
    }

    public function test_local_environment_allows_private_lan_url(): void
    {
        $this->asLocal();

        $this->assertTrue(
            PublicHttpUrl::isAllowed('http://192.168.1.3:8888/live/test/index.m3u8')
        );
    }

    public function test_local_environment_still_rejects_non_http_scheme(): void
    {
        $this->asLocal();

        $this->assertFalse(PublicHttpUrl::isAllowed('ftp://example.com/stream.m3u8'));
    }

    public function test_local_environment_still_rejects_malformed_url(): void
    {
        $this->asLocal();

        $this->assertFalse(PublicHttpUrl::isAllowed('not-a-url'));
    }

    public function test_non_local_environment_rejects_loopback_url(): void
    {
        $this->asProduction();

        $this->assertFalse(
            PublicHttpUrl::isAllowed('http://127.0.0.1:8888/live/test/index.m3u8')
        );
    }

    public function test_non_local_environment_allows_public_address(): void
    {
        $this->asProduction();

        $this->assertTrue(
            PublicHttpUrl::isAllowed('https://8.8.8.8/live/test/index.m3u8')
        );
    }
}
