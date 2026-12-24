<?php

namespace Tests\Unit;

use App\Models\StreamProvider;
use App\Services\StreamUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StreamUrlResolverTest extends TestCase
{
    use RefreshDatabase;

    private StreamUrlResolver $resolver;

    private StreamProvider $pccProvider;

    private StreamProvider $pantauProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pccProvider = StreamProvider::query()->updateOrCreate(
            ['slug' => 'pcctabessmg'],
            [
                'name' => 'PCC Tabes Semarang',
                'url_template' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8',
                'is_active' => true,
            ],
        );

        $this->pantauProvider = StreamProvider::query()->updateOrCreate(
            ['slug' => 'pantausemar'],
            [
                'name' => 'Pantau Semar',
                'url_template' => 'https://livepantau.semarangkota.go.id/{stream_id}/video1_stream.m3u8',
                'is_active' => true,
            ],
        );

        StreamProvider::query()->where('slug', 'mediamtx')->first()?->update(['is_active' => false]);

        $this->resolver = new StreamUrlResolver;
    }

    public function test_resolves_pcctabessmg_stream_url(): void
    {
        $this->assertSame(
            'https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8',
            $this->resolver->resolve('pcctabessmg', '305273463144370038881079')
        );
    }

    public function test_resolves_pantausemar_stream_url(): void
    {
        $this->assertSame(
            'https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8',
            $this->resolver->resolve('pantausemar', '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d')
        );
    }

    public function test_respects_custom_provider_template_and_invalidates_cache(): void
    {
        $this->assertStringContainsString(
            'media.pcctabessmg.xyz',
            (string) $this->resolver->resolve('pcctabessmg', 'abc-123')
        );

        $this->pccProvider->update([
            'url_template' => 'https://cdn.example.com/hls/{stream_id}/index.m3u8',
        ]);

        $this->assertSame(
            'https://cdn.example.com/hls/abc-123/index.m3u8',
            $this->resolver->resolve('pcctabessmg', 'abc-123')
        );
    }

    public function test_rejects_unknown_provider_and_invalid_stream_ids(): void
    {
        $this->assertNull($this->resolver->resolve('unknown', '12345'));
        $this->assertNull($this->resolver->resolve('pcctabessmg', ''));
        $this->assertNull($this->resolver->resolve('pcctabessmg', '../secret'));
        $this->assertNull($this->resolver->resolve('pcctabessmg', 'abc?token=1'));
        $this->assertNull($this->resolver->resolve('pantausemar', 'https://evil.example/a.m3u8'));
        $this->assertSame(
            'https://media.pcctabessmg.xyz:5443/LiveApp/streams/foo/bar.m3u8',
            $this->resolver->resolve('pcctabessmg', 'foo/bar')
        );
    }

    public function test_inactive_provider_does_not_resolve_and_is_hidden(): void
    {
        $this->pccProvider->update(['is_active' => false]);

        $this->assertNull($this->resolver->resolve('pcctabessmg', '305273463144370038881079'));
        $this->assertArrayNotHasKey('pcctabessmg', $this->resolver->providerOptions());
        $this->assertNotContains(
            'https://media.pcctabessmg.xyz:5443',
            $this->resolver->providerOrigins()
        );
    }

    public function test_parses_legacy_urls_from_config_templates(): void
    {
        config([
            'services.streams.providers' => [
                'pcctabessmg' => [
                    'url_template' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8',
                ],
                'pantausemar' => [
                    'url_template' => 'https://livepantau.semarangkota.go.id/{stream_id}/video1_stream.m3u8',
                ],
            ],
        ]);

        $this->assertSame(
            ['provider' => 'pcctabessmg', 'stream_id' => '305273463144370038881079'],
            $this->resolver->parseLegacyUrl('https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8')
        );

        $this->assertSame(
            ['provider' => 'pantausemar', 'stream_id' => '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d'],
            $this->resolver->parseLegacyUrl('https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8')
        );

        $this->assertNull(
            $this->resolver->parseLegacyUrl('https://unknown.example.com/live/foo.m3u8')
        );
    }

    public function test_applies_proxy_only_to_the_configured_upstream(): void
    {
        config([
            'services.hls.proxy_prefix' => '/hls/',
            'services.hls.proxy_upstream' => 'https://livepantau.semarangkota.go.id/',
        ]);

        $this->assertSame(
            '/hls/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8',
            $this->resolver->applyProxy('https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8')
        );

        $this->assertSame(
            '/hls/',
            $this->resolver->applyProxy('https://livepantau.semarangkota.go.id/')
        );

        $this->assertSame(
            'https://media.pcctabessmg.xyz:5443/LiveApp/streams/abc.m3u8',
            $this->resolver->applyProxy('https://media.pcctabessmg.xyz:5443/LiveApp/streams/abc.m3u8')
        );
    }

    public function test_ignores_incomplete_or_invalid_proxy_configuration(): void
    {
        config([
            'services.hls.proxy_prefix' => 'hls',
            'services.hls.proxy_upstream' => 'https://livepantau.semarangkota.go.id',
        ]);

        $url = 'https://livepantau.semarangkota.go.id/stream/video1_stream.m3u8';
        $this->assertSame($url, $this->resolver->applyProxy($url));

        config([
            'services.hls.proxy_prefix' => '/hls',
            'services.hls.proxy_upstream' => null,
        ]);
        $this->assertSame($url, $this->resolver->applyProxy($url));
    }

    public function test_returns_unique_origins_for_active_providers(): void
    {
        $this->assertEqualsCanonicalizing(
            [
                'https://media.pcctabessmg.xyz:5443',
                'https://livepantau.semarangkota.go.id',
            ],
            $this->resolver->providerOrigins()
        );
    }
}
