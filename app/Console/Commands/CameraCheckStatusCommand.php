<?php

namespace App\Console\Commands;

use App\Models\Camera;
use App\Models\Category;
use App\Models\PatrolLog;
use App\Models\Setting;
use App\Rules\PublicHttpUrl;
use App\Services\CameraExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class CameraCheckStatusCommand extends Command
{
    protected $signature = 'cameras:check-status {--only= : Check only specific camera IDs (comma-separated)} {--sync : Sync URLs from API first}';

    protected $description = 'Sync URLs from API and probe stream URLs to determine camera status';

    public function handle(): int
    {
        // Sync URLs from API if --sync flag is used
        if ($this->option('sync')) {
            $this->info('Fetching camera data from API...');

            $response = Http::timeout(10)->get('https://api.pcctabessmg.xyz/live-stream/data.json');

            if (! $response->successful()) {
                $this->error('Failed to fetch from API: '.$response->status());

                return Command::FAILURE;
            }

            $apiData = $response->json();
            $this->info('Fetched '.count($apiData).' streams from API');

            // Get or create categories
            $patrolCategory = Category::firstOrCreate(['slug' => 'patroli', 'name' => 'Live Patroli']);
            $monitoringCategory = Category::firstOrCreate(['slug' => 'monitoring-polsek', 'name' => 'Monitoring – Polsek']);
            $lalinCategory = Category::firstOrCreate(['slug' => 'monitoring-lalin', 'name' => 'Monitoring – Lalin']);
            $pariwisataCategory = Category::firstOrCreate(['slug' => 'pariwisata', 'name' => 'Pariwisata']);
            $kantorCategory = Category::firstOrCreate(['slug' => 'kantor', 'name' => 'Kantor']);

            $processedIds = [];

            foreach ($apiData as $index => $item) {
                $title = $item['title'];
                parse_str(parse_url($item['link'], PHP_URL_QUERY), $query);
                $streamId = $query['name'] ?? null;

                if (! $streamId) {
                    continue;
                }

                $streamUrl = "https://media.pcctabessmg.xyz:5443/LiveApp/streams/{$streamId}.m3u8";
                $targetUrl = $streamUrl;

                // Determine category
                if (stripos($title, 'patroli') !== false) {
                    $category = $patrolCategory;
                } elseif (stripos($title, 'polsek') !== false) {
                    $category = $monitoringCategory;
                } elseif (stripos($title, 'lalin') !== false || stripos($title, 'lantas') !== false) {
                    $category = $lalinCategory;
                } elseif (stripos($title, 'pariwisata') !== false) {
                    $category = $pariwisataCategory;
                } else {
                    $category = $kantorCategory;
                }

                $normalizedName = strtoupper(str_replace(' ', ' ', $title));
                $camera = Camera::where('name', $normalizedName)->first();

                if ($camera) {
                    $changed = false;
                    if ($camera->stream_url !== $streamUrl) {
                        $camera->stream_url = $streamUrl;
                        $changed = true;
                    }
                    if ($camera->target_url !== $targetUrl) {
                        $camera->target_url = $targetUrl;
                        $changed = true;
                    }
                    if ($camera->category_id !== $category->id) {
                        $camera->category_id = $category->id;
                        $changed = true;
                    }
                    if ($camera->order !== $index) {
                        $camera->order = $index;
                        $changed = true;
                    }
                    if ($changed) {
                        $camera->save();
                        $this->info("Updated: [{$normalizedName}]");
                    }
                    $processedIds[] = $camera->id;
                } else {
                    $camera = Camera::create([
                        'name' => $normalizedName,
                        'stream_url' => $streamUrl,
                        'target_url' => $targetUrl,
                        'category_id' => $category->id,
                        'order' => $index,
                        'status' => 'online',
                    ]);
                    $this->info("Created: [{$normalizedName}]");
                    $processedIds[] = $camera->id;
                }
            }
        }

        // Probe URLs for status
        $query = Camera::query();

        if ($only = $this->option('only')) {
            $ids = array_map('intval', explode(',', $only));
            $query->whereIn('id', $ids);
        }

        $cameras = $query->get();

        if ($cameras->isEmpty()) {
            $this->warn('No cameras found.');

            return Command::SUCCESS;
        }

        $prioritySlug = strtolower((string) Setting::get('playback_priority_category', 'patroli'));

        $changed = 0;
        $onlineCount = 0;
        $offlineCount = 0;
        $patrolOnlineCount = 0;
        $patrolOfflineCount = 0;
        $statusChangedCameras = [];
        $detailArray = [];

        foreach ($cameras as $camera) {
            $oldStatus = $camera->status;
            $newStatus = $oldStatus;

            $failureKey = "camera-check-fails:{$camera->id}";

            if (! PublicHttpUrl::isAllowed($camera->stream_url)) {
                $newStatus = 'offline';
            } else {
                try {
                    $response = Http::timeout(10)
                        ->withoutRedirecting()
                        ->withHeaders(['Range' => 'bytes=0-1'])
                        ->get($camera->stream_url);

                    $online = $response->status() >= 200 && $response->status() < 400;
                } catch (\Exception $e) {
                    $online = false;
                }

                if ($online) {
                    Cache::forget($failureKey);
                    $newStatus = 'online';
                } else {
                    $failures = (int) Cache::get($failureKey, 0) + 1;
                    Cache::put($failureKey, $failures, now()->addMinutes(10));
                    $newStatus = $failures >= 2 ? 'offline' : $oldStatus;
                }
            }

            $statusChanged = $oldStatus !== $newStatus;

            if ($newStatus === 'online') {
                $onlineCount++;
            } else {
                $offlineCount++;
            }

            if ($camera->category && $camera->category->slug === $prioritySlug) {
                if ($newStatus === 'online') {
                    $patrolOnlineCount++;
                } else {
                    $patrolOfflineCount++;
                }
            }

            if ($statusChanged) {
                $camera->update(['status' => $newStatus]);
                $changed++;
                $statusChangedCameras[] = $camera->name;
                $this->info("Camera [{$camera->name}]: status={$oldStatus}->{$newStatus}");
            }

            $detailArray[] = [
                'id' => $camera->id,
                'name' => $camera->name,
                'category' => $camera->category?->slug ?? null,
                'status' => $newStatus,
                'stream_online' => $newStatus === 'online',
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

        app(CameraExport::class)->handle();

        $this->info("Checked {$cameras->count()} cameras, {$changed} status changes.");
        $this->info("Patrol log created: {$patrolOnlineCount} patrol online, {$patrolOfflineCount} patrol offline.");

        return Command::SUCCESS;
    }
}
