<?php

namespace App\Observers;

use App\Models\Camera;
use App\Models\StreamProvider;
use App\Services\CameraExport;
use App\Services\StreamUrlResolver;
use Illuminate\Support\Facades\Cache;

class StreamProviderObserver
{
    public function saved(StreamProvider $provider): void
    {
        Cache::forget(StreamUrlResolver::PROVIDERS_CACHE_KEY);

        if ($provider->wasChanged('is_active') && ! $provider->is_active) {
            // Deactivating a provider hard-disables every camera that uses it.
            Camera::query()
                ->where('provider_id', $provider->id)
                ->where('is_live', true)
                ->update(['is_live' => false]);
        }

        app(CameraExport::class)->handle();
    }

    public function deleted(StreamProvider $provider): void
    {
        Cache::forget(StreamUrlResolver::PROVIDERS_CACHE_KEY);
        app(CameraExport::class)->handle();
    }
}
