<?php

namespace App\Console\Commands;

use App\Models\Camera;
use App\Models\PatrolLog;
use App\Models\Setting;
use App\Rules\PublicHttpUrl;
use App\Services\CameraExport;
use App\Services\StreamUrlResolver;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class CameraCheckStatusCommand extends Command
{
    private const PROBE_TIMEOUT_SECONDS = 5;

    private const PROBE_CONCURRENCY = 10;

    protected $signature = 'cameras:check-status {--only= : Check only specific camera IDs (comma-separated)}';

    protected $description = 'Concurrently probe resolved stream URLs to update camera live status';

    public function handle(StreamUrlResolver $resolver, CameraExport $export): int
    {
        $query = Camera::with(['category', 'streamProvider']);

        if ($only = $this->option('only')) {
            $ids = array_values(array_filter(array_map('intval', explode(',', $only))));
            $query->whereIn('id', $ids);
        }

        $cameras = $query->get();

        if ($cameras->isEmpty()) {
            $this->warn('No cameras found.');

            return Command::SUCCESS;
        }

        $results = [];
        $probeTargets = [];

        foreach ($cameras as $camera) {
            $resolvedUrl = $resolver->resolveForCamera($camera);

            if ($resolvedUrl === null) {
                $results[$camera->id] = false;

                continue;
            }

            if (! app()->isLocal() && ! PublicHttpUrl::isAllowed($resolvedUrl)) {
                $results[$camera->id] = false;

                continue;
            }

            $probeTargets[$camera->id] = $resolvedUrl;
        }

        foreach (array_chunk($probeTargets, self::PROBE_CONCURRENCY, true) as $chunk) {
            $fallbackGetTargets = [];

            $headResponses = $this->runPool($chunk, 'head');

            foreach ($chunk as $id => $url) {
                $response = $headResponses[(string) $id] ?? null;

                if ($response instanceof Response) {
                    $status = $response->status();
                    if ($status === 200) {
                        $results[$id] = true;
                    } elseif (in_array($status, [400, 403, 404, 405, 501], true)) {
                        $fallbackGetTargets[$id] = $url;
                    } else {
                        $results[$id] = false;
                    }
                } else {
                    $results[$id] = false;
                }
            }

            if ($fallbackGetTargets !== []) {
                $getResponses = $this->runPool($fallbackGetTargets, 'get');

                foreach ($fallbackGetTargets as $id => $url) {
                    $response = $getResponses[(string) $id] ?? null;
                    $results[$id] = $response instanceof Response
                        && in_array($response->status(), [200, 206], true);
                }
            }
        }

        $prioritySlug = strtolower((string) Setting::get('playback_priority_category', 'patroli'));

        $changed = 0;
        $onlineCount = 0;
        $offlineCount = 0;
        $patrolOnlineCount = 0;
        $patrolOfflineCount = 0;
        $detailArray = [];

        foreach ($cameras as $camera) {
            $oldIsLive = (bool) $camera->is_live;
            $newIsLive = (bool) ($results[$camera->id] ?? false);
            $statusChanged = $oldIsLive !== $newIsLive;

            if ($newIsLive) {
                $onlineCount++;
            } else {
                $offlineCount++;
            }

            if ($camera->is_enabled && $camera->category && $camera->category->slug === $prioritySlug) {
                if ($newIsLive) {
                    $patrolOnlineCount++;
                } else {
                    $patrolOfflineCount++;
                }
            }

            if ($statusChanged) {
                Camera::withoutEvents(fn () => $camera->update(['is_live' => $newIsLive]));
                $changed++;
                $oldLabel = $oldIsLive ? 'live' : 'offline';
                $newLabel = $newIsLive ? 'live' : 'offline';
                $this->info("Camera [{$camera->name}]: is_live={$oldLabel}->{$newLabel}");
            }

            $detailArray[] = [
                'id' => $camera->id,
                'name' => $camera->name,
                'provider' => $camera->provider,
                'stream_id' => $camera->stream_id,
                'category' => $camera->category?->slug ?? null,
                'is_live' => $newIsLive,
                'is_enabled' => (bool) $camera->is_enabled,
                'status' => $newIsLive ? 'online' : 'offline',
                'stream_online' => $newIsLive,
                'status_changed' => $statusChanged,
            ];
        }

        $patrolStatus = $offlineCount > 0 ? 'partial' : 'success';

        PatrolLog::create([
            'status' => $patrolStatus,
            'total_cameras' => $cameras->count(),
            'online_count' => $onlineCount,
            'offline_count' => $offlineCount,
            'status_changed_count' => $changed,
            'patrol_online_count' => $patrolOnlineCount,
            'patrol_offline_count' => $patrolOfflineCount,
            'details' => $detailArray,
            'checked_at' => now(),
        ]);

        $export->handle();

        $this->info("Checked {$cameras->count()} cameras, {$changed} status changes.");
        $this->info("Patrol log created: {$patrolOnlineCount} patrol online, {$patrolOfflineCount} patrol offline.");

        return Command::SUCCESS;
    }

    /**
     * @param  array<int, string>  $targets
     * @return array<string, mixed>
     */
    private function runPool(array $targets, string $method): array
    {
        try {
            return Http::pool(function (Pool $pool) use ($targets, $method): array {
                $requests = [];
                foreach ($targets as $id => $url) {
                    $request = $pool->as((string) $id)
                        ->withHeaders([
                            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                            'Referer' => 'https://pantausemar.semarangkota.go.id/',
                        ])
                        ->timeout(self::PROBE_TIMEOUT_SECONDS)
                        ->withoutRedirecting();

                    $requests[] = $method === 'get'
                        ? $request->get($url)
                        : $request->head($url);
                }

                return $requests;
            });
        } catch (\Throwable) {
            return [];
        }
    }
}
