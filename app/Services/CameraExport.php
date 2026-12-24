<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\Category;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

class CameraExport
{
    public function __construct(
        private readonly ?StreamUrlResolver $resolver = null,
    ) {}

    /**
     * Resolve the export path, falling back when the cached config predates the key.
     */
    public static function path(): string
    {
        return config('services.cameras.export_path') ?: storage_path('app/public/cameras.json');
    }

    public function handle(): void
    {
        $resolver = $this->resolver ?? app(StreamUrlResolver::class);

        $cameras = Camera::with(['category', 'streamProvider'])
            ->visibleToPublic()
            ->orderBy('order')
            ->get()
            ->map(function (Camera $camera) use ($resolver): ?array {
                $streamUrl = $resolver->resolveForCamera($camera);
                if ($streamUrl === null) {
                    return null;
                }

                $proxiedStreamUrl = $resolver->applyProxy($streamUrl);

                return [
                    'id' => $camera->id,
                    'name' => $camera->name,
                    'provider' => $camera->provider,
                    'stream_id' => $camera->stream_id,
                    'stream_url' => $proxiedStreamUrl,
                    'target_url' => $proxiedStreamUrl,
                    'category' => $camera->category->slug ?? '',
                    'is_live' => $camera->is_live,
                    'is_enabled' => $camera->is_enabled,
                    'status' => 'online',
                ];
            })
            ->filter()
            ->values();

        $categories = Category::all()
            ->map(fn (Category $category) => [
                'value' => $category->slug,
                'label' => $category->name,
            ]);

        $data = [
            'cameras' => $cameras,
            'categories' => $categories,
        ];

        $path = self::path();
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        Cache::forget('cameras_json');
        Cache::forget('cameras_page');
    }
}
