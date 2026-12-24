<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CameraJsonTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('cameras_json');

        $path = config('services.cameras.export_path');
        File::put($path, json_encode([
            'cameras' => [
                [
                    'id' => 1,
                    'name' => 'Camera 1',
                    'provider' => 'pcctabessmg',
                    'stream_id' => '305273463144370038881079',
                    'stream_url' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8',
                    'target_url' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8',
                    'category' => 'traffic',
                    'is_live' => true,
                    'is_enabled' => true,
                    'status' => 'online',
                ],
                [
                    'id' => 2,
                    'name' => 'Camera 2',
                    'provider' => 'pantausemar',
                    'stream_id' => '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d',
                    'stream_url' => 'https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8',
                    'target_url' => 'https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8',
                    'category' => 'parking',
                    'is_live' => true,
                    'is_enabled' => true,
                    'status' => 'online',
                ],
            ],
            'categories' => [
                ['value' => 'traffic', 'label' => 'Traffic'],
                ['value' => 'parking', 'label' => 'Parking'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    protected function tearDown(): void
    {
        $path = config('services.cameras.export_path');
        if (File::exists($path)) {
            File::delete($path);
        }
        parent::tearDown();
    }

    public function test_returns_cameras_json(): void
    {
        $response = $this->get('/cameras.json');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'cameras' => [
                '*' => ['id', 'name', 'provider', 'stream_id', 'stream_url', 'target_url', 'category', 'is_live', 'is_enabled', 'status'],
            ],
            'categories',
        ]);
    }

    public function test_returns_empty_when_no_cameras_exist(): void
    {
        $path = config('services.cameras.export_path');
        if (File::exists($path)) {
            File::delete($path);
        }
        Cache::forget('cameras_json');

        $response = $this->get('/cameras.json');

        $response->assertStatus(200);
        $response->assertJson(['cameras' => [], 'categories' => []]);
    }

    public function test_returns_no_cache_header(): void
    {
        $response = $this->get('/cameras.json');

        $response->assertHeader('Cache-Control');
        $this->assertStringContainsString('max-age=5', $response->headers->get('Cache-Control'));
    }

    public function test_returns_all_cameras(): void
    {
        $response = $this->get('/cameras.json');

        $response->assertJsonCount(2, 'cameras');
        $response->assertJsonCount(2, 'categories');
    }

    public function test_returns_online_camera_data(): void
    {
        $response = $this->get('/cameras.json');

        $response->assertJsonPath('cameras.0.is_live', true);
        $response->assertJsonPath('cameras.0.is_enabled', true);
        $response->assertJsonPath('cameras.1.status', 'online');
    }
}
