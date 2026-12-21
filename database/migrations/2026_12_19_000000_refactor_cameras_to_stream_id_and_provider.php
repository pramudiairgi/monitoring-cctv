<?php

use App\Services\StreamUrlResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', function (Blueprint $table) {
            $table->string('provider', 64)->nullable();
            $table->string('stream_id', 255)->nullable();
            $table->boolean('is_live')->default(false);
            $table->boolean('is_enabled')->default(true);
        });

        $resolver = app(StreamUrlResolver::class);
        $rows = DB::table('cameras')->select(['id', 'stream_url', 'status'])->get();

        $unmapped = [];
        $seen = [];
        $duplicates = [];

        foreach ($rows as $row) {
            $parsed = $resolver->parseLegacyUrl($row->stream_url);
            if ($parsed === null) {
                $unmapped[] = "#{$row->id}: {$row->stream_url}";

                continue;
            }

            $key = "{$parsed['provider']}:{$parsed['stream_id']}";
            if (isset($seen[$key])) {
                $duplicates[] = "#{$row->id} duplicates #{$seen[$key]} ({$key})";

                continue;
            }
            $seen[$key] = $row->id;

            DB::table('cameras')
                ->where('id', $row->id)
                ->update([
                    'provider' => $parsed['provider'],
                    'stream_id' => $parsed['stream_id'],
                    'is_live' => $row->status === 'online',
                    'is_enabled' => true,
                ]);
        }

        if ($unmapped !== []) {
            throw new RuntimeException(
                'Cannot migrate cameras with unrecognized stream_url values: '.implode('; ', $unmapped)
            );
        }

        if ($duplicates !== []) {
            throw new RuntimeException(
                'Cannot add unique (provider, stream_id) index due to duplicate rows: '.implode('; ', $duplicates)
            );
        }

        Schema::table('cameras', function (Blueprint $table) {
            $table->string('provider', 64)->nullable(false)->change();
            $table->string('stream_id', 255)->nullable(false)->change();
            $table->unique(['provider', 'stream_id']);
            $table->index(['is_live', 'is_enabled'], 'idx_cameras_live_enabled');
            $table->dropIndex('idx_cameras_status');
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropColumn(['stream_url', 'adaptive_url', 'target_url', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('cameras', function (Blueprint $table) {
            $table->string('stream_url')->nullable();
            $table->string('adaptive_url')->nullable();
            $table->string('target_url')->nullable();
            $table->enum('status', ['online', 'offline'])->default('offline');
        });

        $resolver = app(StreamUrlResolver::class);
        $rows = DB::table('cameras')->select(['id', 'provider', 'stream_id', 'is_live'])->get();

        $unresolved = [];
        foreach ($rows as $row) {
            $streamUrl = $resolver->resolve($row->provider, $row->stream_id);
            if ($streamUrl === null) {
                $unresolved[] = "#{$row->id} ({$row->provider}:{$row->stream_id})";

                continue;
            }

            DB::table('cameras')
                ->where('id', $row->id)
                ->update([
                    'stream_url' => $streamUrl,
                    'adaptive_url' => null,
                    'target_url' => null,
                    'status' => $row->is_live ? 'online' : 'offline',
                ]);
        }

        if ($unresolved !== []) {
            throw new RuntimeException(
                'Cannot rollback cameras with unresolvable (provider, stream_id): '.implode('; ', $unresolved)
            );
        }

        Schema::table('cameras', function (Blueprint $table) {
            $table->string('stream_url')->nullable(false)->change();
            $table->index('status', 'idx_cameras_status');
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropUnique(['provider', 'stream_id']);
            $table->dropIndex('idx_cameras_live_enabled');
        });

        Schema::table('cameras', function (Blueprint $table) {
            $table->dropColumn(['provider', 'stream_id', 'is_live', 'is_enabled']);
        });
    }
};
