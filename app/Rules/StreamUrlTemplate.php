<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class StreamUrlTemplate implements ValidationRule
{
    public const PLACEHOLDER = '{stream_id}';

    public const SAMPLE_STREAM_ID = 'sample-stream';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (($error = static::error($value)) !== null) {
            $fail($error);
        }
    }

    public static function isAllowed(?string $template): bool
    {
        return is_string($template) && static::error($template) === null;
    }

    public static function error(?string $template): ?string
    {
        if (! is_string($template)) {
            return 'The URL template must be a string.';
        }

        $template = trim($template);

        if ($template === '') {
            return 'The URL template is required.';
        }

        if (strlen($template) > 2048) {
            return 'The URL template may not be greater than 2048 characters.';
        }

        if (substr_count($template, self::PLACEHOLDER) !== 1) {
            return 'The URL template must contain exactly one {stream_id} placeholder.';
        }

        $withoutPlaceholder = str_replace(self::PLACEHOLDER, '', $template);
        if (preg_match('/\{[^}]+\}/', $withoutPlaceholder) === 1) {
            return 'The URL template contains an unsupported placeholder.';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/?\#]*\{stream_id\}#i', $template) === 1) {
            return 'The {stream_id} placeholder cannot be placed in the scheme, credentials, or host.';
        }

        $sample = static::sample($template);
        $parts = parse_url($sample);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'The URL template must produce a valid URL.';
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'The URL template must use http or https.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL template must not contain credentials.';
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return 'The URL template contains an invalid port.';
        }

        if (! PublicHttpUrl::isAllowed($sample)) {
            return 'The URL template must resolve to a public http(s) host or an explicitly allowed host.';
        }

        return null;
    }

    public static function sample(string $template, string $streamId = self::SAMPLE_STREAM_ID): string
    {
        return str_replace(self::PLACEHOLDER, $streamId, trim($template));
    }
}
