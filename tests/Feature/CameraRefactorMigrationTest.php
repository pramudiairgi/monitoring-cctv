<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class CameraRefactorMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_19_000000_refactor_cameras_to_stream_id_and_provider.php');
    }

    private function recreateLegacyCamerasTable(): void
    {
        Schema::dropIfExists('cameras');

        Schema::create('cameras', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('stream_url');
            $table->string('adaptive_url')->nullable();
            $table->string('target_url')->nullable();
            $table->unsignedBigInteger('category_id');
            $table->enum('status', ['online', 'offline'])->default('online');
            $table->integer('order')->default(0);
            $table->timestamps();
            $table->index('status', 'idx_cameras_status');
        });
    }

    private function insertLegacyCamera(int $id, string $streamUrl, string $status = 'online'): void
    {
        DB::table('cameras')->insert([
            'id' => $id,
            'name' => "Camera {$id}",
            'stream_url' => $streamUrl,
            'category_id' => 1,
            'status' => $status,
            'order' => $id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertLegacySchemaUntouched(): void
    {
        $this->assertTrue(Schema::hasColumn('cameras', 'stream_url'));
        $this->assertTrue(Schema::hasColumn('cameras', 'status'));
        $this->assertFalse(Schema::hasColumn('cameras', 'provider'));
        $this->assertFalse(Schema::hasColumn('cameras', 'stream_id'));
    }

    public function test_unrecognized_stream_url_aborts_before_schema_changes(): void
    {
        $this->recreateLegacyCamerasTable();
        $this->insertLegacyCamera(
            31,
            'https://media.pcctabessmg.xyz:5443/LiveApp/play.html?name=305273463144370038881079&_=1790839711061.m3u8'
        );
        $this->insertLegacyCamera(
            54,
            'https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8'
        );

        try {
            $this->migration()->up();
            $this->fail('Expected the migration preflight to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cannot migrate cameras table', $exception->getMessage());
            $this->assertStringContainsString('unrecognized stream_url', $exception->getMessage());
            $this->assertStringContainsString('#31', $exception->getMessage());
        }

        $this->assertLegacySchemaUntouched();
        $this->assertSame(2, DB::table('cameras')->count());
    }

    public function test_duplicate_provider_and_stream_id_aborts_before_schema_changes(): void
    {
        $this->recreateLegacyCamerasTable();
        $url = 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/305273463144370038881079.m3u8';
        $this->insertLegacyCamera(31, $url);
        $this->insertLegacyCamera(54, $url);

        try {
            $this->migration()->up();
            $this->fail('Expected the migration preflight to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cannot migrate cameras table', $exception->getMessage());
            $this->assertStringContainsString('duplicate (provider, stream_id) values', $exception->getMessage());
            $this->assertStringContainsString('#54 duplicates #31', $exception->getMessage());
        }

        $this->assertLegacySchemaUntouched();
        $this->assertSame(2, DB::table('cameras')->count());
    }

    public function test_valid_legacy_rows_are_converted_and_old_columns_removed(): void
    {
        $this->recreateLegacyCamerasTable();
        $this->insertLegacyCamera(
            1,
            'https://media.pcctabessmg.xyz:5443/LiveApp/streams/cam-abc.m3u8',
            'online'
        );
        $this->insertLegacyCamera(
            2,
            'https://livepantau.semarangkota.go.id/41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d/video1_stream.m3u8',
            'offline'
        );

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('cameras', 'provider'));
        $this->assertTrue(Schema::hasColumn('cameras', 'stream_id'));
        $this->assertTrue(Schema::hasColumn('cameras', 'is_live'));
        $this->assertTrue(Schema::hasColumn('cameras', 'is_enabled'));
        $this->assertFalse(Schema::hasColumn('cameras', 'stream_url'));
        $this->assertFalse(Schema::hasColumn('cameras', 'adaptive_url'));
        $this->assertFalse(Schema::hasColumn('cameras', 'target_url'));
        $this->assertFalse(Schema::hasColumn('cameras', 'status'));

        $this->assertDatabaseHas('cameras', [
            'id' => 1,
            'provider' => 'pcctabessmg',
            'stream_id' => 'cam-abc',
            'is_live' => 1,
            'is_enabled' => 1,
        ]);
        $this->assertDatabaseHas('cameras', [
            'id' => 2,
            'provider' => 'pantausemar',
            'stream_id' => '41bedb9a-b93f-4f7d-b1a4-b6d0bc166c7d',
            'is_live' => 0,
            'is_enabled' => 1,
        ]);
    }
}
