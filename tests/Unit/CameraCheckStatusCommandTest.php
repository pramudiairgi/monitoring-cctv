<?php

namespace Tests\Unit;

use App\Models\Camera;
use App\Models\Category;
use App\Models\PatrolLog;
use App\Models\Setting;
use App\Models\StreamProvider;
use App\Services\CameraExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CameraCheckStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private StreamProvider $pccProvider;

    private StreamProvider $pantauProvider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pccProvider = StreamProvider::query()->updateOrCreate(
            ['slug' => 'pcctabessmg'],
            [
                'name' => 'PCC Tabes Semarang',
                'url_template' => 'https://93.184.216.34/LiveApp/streams/{stream_id}.m3u8',
                'is_active' => true,
            ],
        );

        $this->pantauProvider = StreamProvider::query()->updateOrCreate(
            ['slug' => 'pantausemar'],
            [
                'name' => 'Pantau Semar',
                'url_template' => 'https://93.184.216.34/{stream_id}/video1_stream.m3u8',
                'is_active' => true,
            ],
        );

        $this->category = Category::factory()->create([
            'name' => 'Traffic',
            'slug' => 'traffic',
        ]);
    }

    public function test_sets_is_live_true_when_resolved_url_responds_200(): void
    {
        Http::fake([
            'https://93.184.216.34/LiveApp/streams/cam-1.m3u8' => Http::response('', 200),
        ]);

        $camera = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'cam-1',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertTrue($camera->fresh()->is_live);
    }

    public function test_sets_is_live_false_when_resolved_url_responds_404(): void
    {
        Http::fake([
            'https://93.184.216.34/LiveApp/streams/cam-404.m3u8' => Http::response('', 404),
        ]);

        $camera = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'cam-404',
            'is_live' => true,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertFalse($camera->fresh()->is_live);
    }

    public function test_sets_is_live_false_on_timeout(): void
    {
        Http::fake([
            'https://93.184.216.34/LiveApp/streams/cam-timeout.m3u8' => function () {
                throw new ConnectionException('Connection timed out');
            },
        ]);

        $camera = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'cam-timeout',
            'is_live' => true,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertFalse($camera->fresh()->is_live);
    }

    public function test_falls_back_to_get_when_head_returns_405(): void
    {
        Http::fake(function ($request) {
            if ($request->method() === 'HEAD') {
                return Http::response('', 405);
            }

            return Http::response('#EXTM3U', 206);
        });

        $camera = Camera::factory()->create([
            'provider_id' => $this->pantauProvider->id,
            'stream_id' => '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertTrue($camera->fresh()->is_live);
    }

    public function test_checks_multiple_providers_concurrently(): void
    {
        Http::fake([
            'https://93.184.216.34/LiveApp/streams/stream1.m3u8' => Http::response('', 200),
            'https://93.184.216.34/LiveApp/streams/stream2.m3u8' => Http::response('', 404),
            'https://93.184.216.34/uuid-3/video1_stream.m3u8' => Http::response('', 200),
        ]);

        $camera1 = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'stream1',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);
        $camera2 = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'stream2',
            'is_live' => true,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);
        $camera3 = Camera::factory()->create([
            'provider_id' => $this->pantauProvider->id,
            'stream_id' => 'uuid-3',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertTrue($camera1->fresh()->is_live);
        $this->assertFalse($camera2->fresh()->is_live);
        $this->assertTrue($camera3->fresh()->is_live);
    }

    public function test_counts_custom_priority_slug_from_settings(): void
    {
        Http::fake([
            'https://93.184.216.34/LiveApp/streams/patrol-1.m3u8' => Http::response('', 200),
        ]);

        Setting::set('playback_priority_category', 'live-patroli');
        $category = Category::factory()->create([
            'name' => 'Live Patroli',
            'slug' => 'live-patroli',
        ]);

        $camera = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'patrol-1',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();

        $this->assertTrue($camera->fresh()->is_live);
        $this->assertEquals(
            1,
            PatrolLog::latest('checked_at')->first()->patrol_online_count
        );
    }

    public function test_export_includes_only_live_and_enabled_cameras(): void
    {
        $liveEnabled = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'visible-1',
            'is_live' => true,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);
        Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'live-disabled',
            'is_live' => true,
            'is_enabled' => false,
            'category_id' => $this->category->id,
        ]);
        Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'offline-enabled',
            'is_live' => false,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        app(CameraExport::class)->handle();

        $payload = json_decode(File::get(CameraExport::path()), true);

        $this->assertCount(1, $payload['cameras']);
        $this->assertSame($liveEnabled->id, $payload['cameras'][0]['id']);
        $this->assertSame('https://93.184.216.34/LiveApp/streams/visible-1.m3u8', $payload['cameras'][0]['stream_url']);
        $this->assertArrayNotHasKey('adaptive_url', $payload['cameras'][0]);
        $this->assertTrue($payload['cameras'][0]['is_live']);
        $this->assertTrue($payload['cameras'][0]['is_enabled']);
    }

    public function test_pool_exception_does_not_crash_command(): void
    {
        Http::fake(function () {
            throw new \Exception('Unexpected pool error');
        });

        $camera = Camera::factory()->create([
            'provider_id' => $this->pccProvider->id,
            'stream_id' => 'cam-err',
            'is_live' => true,
            'is_enabled' => true,
            'category_id' => $this->category->id,
        ]);

        $this->artisan('cameras:check-status')->assertSuccessful();
        $this->assertFalse($camera->fresh()->is_live);
    }
}
