<?php

namespace Tests\Unit;

use App\Services\CameraExport;
use Tests\TestCase;

class CameraExportPathTest extends TestCase
{
    public function test_uses_configured_export_path(): void
    {
        config(['services.cameras.export_path' => '/tmp/cameras.json']);

        $this->assertSame('/tmp/cameras.json', CameraExport::path());
    }

    public function test_falls_back_to_default_path_when_config_is_missing(): void
    {
        config(['services.cameras.export_path' => null]);

        $this->assertSame(storage_path('app/public/cameras.json'), CameraExport::path());
    }
}
