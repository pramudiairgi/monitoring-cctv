<?php

namespace App\Observers;

use App\Models\Camera;
use App\Services\CameraExport;

class CameraObserver
{
    public function saved(Camera $camera): void
    {
        if (
            $camera->wasRecentlyCreated
            || $camera->isDirty(['provider_id', 'stream_id', 'is_live', 'is_enabled', 'order', 'name', 'category_id'])
        ) {
            app(CameraExport::class)->handle();
        }
    }

    public function deleted(Camera $camera): void
    {
        app(CameraExport::class)->handle();
    }
}
