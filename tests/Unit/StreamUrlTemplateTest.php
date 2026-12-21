<?php

namespace Tests\Unit;

use App\Rules\StreamUrlTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StreamUrlTemplateTest extends TestCase
{
    #[DataProvider('validTemplates')]
    public function test_accepts_valid_templates(string $template): void
    {
        $this->assertTrue(StreamUrlTemplate::isAllowed($template), "Expected valid: {$template}");
        $this->assertSame([], validator(
            ['url_template' => $template],
            ['url_template' => [new StreamUrlTemplate]],
        )->errors()->all());
    }

    public static function validTemplates(): array
    {
        return [
            'path placeholder' => ['https://93.184.216.34/live/{stream_id}/index.m3u8'],
            'query preserved' => ['http://93.184.216.34:8080/{stream_id}/index.m3u8?cookieCheck=1'],
            'prefix and suffix' => ['https://93.184.216.34/LiveApp/streams/{stream_id}.m3u8'],
        ];
    }

    #[DataProvider('invalidTemplates')]
    public function test_rejects_invalid_templates(string $template): void
    {
        $this->assertFalse(StreamUrlTemplate::isAllowed($template), "Expected invalid: {$template}");

        $validator = validator(
            ['url_template' => $template],
            ['url_template' => [new StreamUrlTemplate]],
        );
        $this->assertTrue($validator->fails());
    }

    public static function invalidTemplates(): array
    {
        return [
            'missing placeholder' => ['https://93.184.216.34/live/index.m3u8'],
            'multiple placeholders' => ['https://93.184.216.34/{stream_id}/{stream_id}.m3u8'],
            'unsupported placeholder' => ['https://93.184.216.34/{stream_id}/{quality}.m3u8'],
            'placeholder in host' => ['https://{stream_id}.example.com/live.m3u8'],
            'placeholder in scheme' => ['{stream_id}://93.184.216.34/live.m3u8'],
            'non-http scheme' => ['ftp://93.184.216.34/live/{stream_id}.m3u8'],
            'credentials' => ['https://user:pass@93.184.216.34/live/{stream_id}.m3u8'],
            'private host' => ['http://127.0.0.1:8080/live/{stream_id}.m3u8'],
            'missing host' => ['https:///live/{stream_id}.m3u8'],
        ];
    }

    public function test_allows_private_host_when_explicitly_allowlisted(): void
    {
        config(['services.cameras.allowed_hosts' => ['10.0.2.2']]);

        $this->assertTrue(StreamUrlTemplate::isAllowed(
            'http://10.0.2.2:8888/{stream_id}/index.m3u8?cookieCheck=1'
        ));
    }

    public function test_builds_preview_with_sample_stream_id(): void
    {
        $this->assertSame(
            'https://93.184.216.34/live/sample-stream/index.m3u8',
            StreamUrlTemplate::sample('https://93.184.216.34/live/{stream_id}/index.m3u8')
        );
    }
}
