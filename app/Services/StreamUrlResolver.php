<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\StreamProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class StreamUrlResolver
{
    public const STREAM_ID_PATTERN = '/^(?=.{1,255}$)[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*$/';

    public const PROVIDERS_CACHE_KEY = 'stream_providers.active';

    /**
     * @return array<string, array{label?: string, url_template?: string|null}>
     */
    public function providers(): array
    {
        try {
            return Cache::rememberForever(
                self::PROVIDERS_CACHE_KEY,
                fn (): array => StreamProvider::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get()
                    ->mapWithKeys(fn (StreamProvider $provider): array => [
                        $provider->slug => [
                            'label' => $provider->name,
                            'url_template' => $provider->url_template,
                        ],
                    ])
                    ->all(),
            );
        } catch (QueryException $exception) {
            // Legacy migrations run before the stream_providers table exists.
            if (! Schema::hasTable('stream_providers')) {
                return $this->legacyProviders();
            }

            throw $exception;
        }
    }

    /**
     * @return list<string>
     */
    public function providerKeys(): array
    {
        return array_keys($this->providers());
    }

    /**
     * @return array<string, string>
     */
    public function providerOptions(): array
    {
        $options = [];
        foreach ($this->providers() as $key => $provider) {
            $options[$key] = (string) ($provider['label'] ?? $key);
        }

        return $options;
    }

    public function isValidProvider(?string $provider): bool
    {
        return is_string($provider) && array_key_exists($provider, $this->providers());
    }

    public function isValidStreamId(?string $streamId): bool
    {
        return is_string($streamId) && preg_match(self::STREAM_ID_PATTERN, $streamId) === 1;
    }

    public function resolve(?string $provider, ?string $streamId): ?string
    {
        if (! $this->isValidProvider($provider) || ! $this->isValidStreamId($streamId)) {
            return null;
        }

        return $this->resolveTemplate(
            $this->providers()[$provider]['url_template'] ?? null,
            $streamId,
        );
    }

    public function resolveForProvider(?StreamProvider $provider, ?string $streamId): ?string
    {
        if (! $provider instanceof StreamProvider || ! $provider->is_active) {
            return null;
        }

        return $this->resolveTemplate($provider->url_template, $streamId);
    }

    public function resolveTemplate(?string $template, ?string $streamId): ?string
    {
        if (! $this->isValidStreamId($streamId)) {
            return null;
        }

        $template = trim((string) $template);
        if ($template === '' || substr_count($template, '{stream_id}') !== 1) {
            return null;
        }

        return str_replace('{stream_id}', $streamId, $template);
    }

    public function resolveForCamera(Camera $camera): ?string
    {
        $provider = $camera->relationLoaded('streamProvider')
            ? $camera->streamProvider
            : $camera->streamProvider()->first();

        return $this->resolveForProvider($provider, $camera->stream_id);
    }

    public function applyProxy(string $url): string
    {
        $prefix = config('services.hls.proxy_prefix');
        $upstream = config('services.hls.proxy_upstream');

        if (! is_string($prefix) || ! is_string($upstream)) {
            return $url;
        }

        $prefix = rtrim(trim($prefix), '/');
        $upstream = rtrim(trim($upstream), '/');

        if (! str_starts_with($prefix, '/') || $prefix === '') {
            return $url;
        }

        $scheme = parse_url($upstream, PHP_URL_SCHEME);
        $host = parse_url($upstream, PHP_URL_HOST);
        if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
            return $url;
        }

        if ($url !== $upstream && ! str_starts_with($url, $upstream.'/')) {
            return $url;
        }

        $path = substr($url, strlen($upstream));

        return $prefix.($path === '' ? '/' : $path);
    }

    /**
     * Extract unique origins (scheme://host[:port]) from active provider templates
     * for preconnect/dns-prefetch links.
     *
     * @return list<string>
     */
    public function providerOrigins(): array
    {
        $origins = [];
        foreach ($this->providers() as $provider) {
            $template = trim((string) ($provider['url_template'] ?? ''));
            if ($template === '') {
                continue;
            }

            $parts = parse_url(str_replace('{stream_id}', 'placeholder', $template));
            if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
                continue;
            }

            $origin = $parts['scheme'].'://'.$parts['host'];
            if (! empty($parts['port'])) {
                $origin .= ':'.$parts['port'];
            }

            $origins[$origin] = true;
        }

        return array_keys($origins);
    }

    /**
     * Parse a legacy full stream URL back into ['provider' => ..., 'stream_id' => ...].
     *
     * @return array{provider: string, stream_id: string}|null
     */
    public function parseLegacyUrl(?string $url): ?array
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);
        if ($url === '') {
            return null;
        }

        foreach ($this->legacyProviders() as $providerKey => $provider) {
            $template = trim((string) ($provider['url_template'] ?? ''));
            if ($template === '' || ! str_contains($template, '{stream_id}')) {
                continue;
            }

            $parts = explode('{stream_id}', $template);
            if (count($parts) !== 2) {
                continue;
            }

            $pattern = '#^'.preg_quote($parts[0], '#').'(?P<stream_id>[A-Za-z0-9_-]{1,255})'.preg_quote($parts[1], '#').'$#';
            if (preg_match($pattern, $url, $matches) === 1) {
                return [
                    'provider' => $providerKey,
                    'stream_id' => $matches['stream_id'],
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, array{label?: string, url_template?: string|null}>
     */
    private function legacyProviders(): array
    {
        $providers = config('services.streams.providers', []);

        return is_array($providers) ? $providers : [];
    }
}
