<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            $table->text('url_template');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();

        $rows = [];
        foreach ($this->configuredProviders() as $slug => $provider) {
            $rows[] = [
                'name' => (string) ($provider['label'] ?? $slug),
                'slug' => (string) $slug,
                'url_template' => trim((string) ($provider['url_template'] ?? '')),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('stream_providers')->insert($rows);

        Schema::table('cameras', function (Blueprint $table) {
            $table->unsignedBigInteger('provider_id')->nullable()->after('name');
        });

        $providerIds = DB::table('stream_providers')->pluck('id', 'slug');
        $updates = [];
        $unmapped = [];

        foreach (DB::table('cameras')->select(['id', 'provider'])->get() as $camera) {
            $providerId = $providerIds[$camera->provider] ?? null;

            if ($providerId === null) {
                $unmapped[] = "#{$camera->id} ({$camera->provider})";

                continue;
            }

            $updates[$providerId][] = $camera->id;
        }

        if ($unmapped !== []) {
            throw new RuntimeException(
                'Cannot link cameras to stream providers; unknown provider values: '.implode('; ', $unmapped)
            );
        }

        foreach ($updates as $providerId => $cameraIds) {
            DB::table('cameras')
                ->whereIn('id', $cameraIds)
                ->update(['provider_id' => $providerId]);
        }

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropUnique(['provider', 'stream_id']);
            $table->dropColumn('provider');
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->unsignedBigInteger('provider_id')->nullable(false)->change();
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->foreign('provider_id')->references('id')->on('stream_providers')->restrictOnDelete();
            $table->unique(['provider_id', 'stream_id']);
        });
    }

    public function down(): void
    {
        Schema::table('cameras', function (Blueprint $table) {
            $table->string('provider', 64)->nullable()->after('name');
        });

        $providerSlugs = DB::table('stream_providers')->pluck('slug', 'id');
        $unmapped = [];

        foreach (DB::table('cameras')->select(['id', 'provider_id'])->get() as $camera) {
            $slug = $providerSlugs[$camera->provider_id] ?? null;

            if ($slug === null) {
                $unmapped[] = "#{$camera->id} (provider_id={$camera->provider_id})";

                continue;
            }

            DB::table('cameras')
                ->where('id', $camera->id)
                ->update(['provider' => $slug]);
        }

        if ($unmapped !== []) {
            throw new RuntimeException(
                'Cannot rollback stream provider references for cameras: '.implode('; ', $unmapped)
            );
        }

        Schema::table('cameras', function (Blueprint $table) {
            $table->string('provider', 64)->nullable(false)->change();
            $table->unique(['provider', 'stream_id']);
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropUnique(['provider_id', 'stream_id']);
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropForeign(['provider_id']);
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropColumn('provider_id');
        });

        Schema::dropIfExists('stream_providers');
    }

    /**
     * @return array<string, array{label: string, url_template: string}>
     */
    private function configuredProviders(): array
    {
        $defaults = [
            'pcctabessmg' => [
                'label' => 'PCC Tabes Semarang',
                'url_template' => 'https://media.pcctabessmg.xyz:5443/LiveApp/streams/{stream_id}.m3u8',
            ],
            'pantausemar' => [
                'label' => 'Pantau Semar',
                'url_template' => 'https://livepantau.semarangkota.go.id/{stream_id}/video1_stream.m3u8',
            ],
            'mediamtx' => [
                'label' => 'MediaMTX Local',
                'url_template' => 'http://10.0.2.2:8888/{stream_id}/index.m3u8?cookieCheck=1',
            ],
        ];

        $configured = config('services.streams.providers', []);
        if (! is_array($configured)) {
            return $defaults;
        }

        foreach ($configured as $slug => $provider) {
            if (! is_string($slug) || $slug === '' || ! is_array($provider)) {
                continue;
            }

            $template = trim((string) ($provider['url_template'] ?? ''));

            $defaults[$slug] = [
                'label' => (string) ($provider['label'] ?? $defaults[$slug]['label'] ?? $slug),
                'url_template' => $template !== '' ? $template : (string) ($defaults[$slug]['url_template'] ?? ''),
            ];
        }

        return array_filter(
            $defaults,
            fn (array $provider): bool => $provider['url_template'] !== '',
        );
    }
};
