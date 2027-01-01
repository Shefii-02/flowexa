<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Registry\RemoteFile;
use App\Models\Company;
use App\Support\Meta\MediaRules;
use App\Support\Meta\MetaMediaUploader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The AI connector hands a template header image to the portal as a downloaded temp file: that file must pass the same rules and reach Meta. */
class TemplateMediaUploadTest extends TestCase
{
    private function png(int $w = 1200, int $h = 628): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
        ob_start(); imagepng($im); return (string) ob_get_clean();
    }

    private function company(): Company
    {
        $c = new Company();
        $c->forceFill(['id' => 5, 'meta_app_id' => '123456789', 'wa_access_token' => encrypt('EAAtoken')]);
        return $c;
    }

    private function fakeMeta(): void
    {
        Http::fake([
            'graph.facebook.com/*/123456789/uploads' => Http::response(['id' => 'upload:ABC'], 200),
            'graph.facebook.com/*/upload:ABC'        => Http::response(['h' => '4::aW1hZ2U='], 200),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('links')]
    public function test_a_public_image_link_becomes_a_template_header_sample(string $link, string $mime): void
    {
        Storage::fake('public');
        Http::preventStrayRequests();
        $this->fakeMeta();
        Http::fake(['8.8.8.8/*' => Http::response($this->png(), 200, ['Content-Type' => $mime])] + []);

        [$file, $err] = RemoteFile::fetch($link);
        $this->assertNull($err, (string) $err);
        $this->assertNull(MediaRules::validate($file, MediaRules::forHeaderFormat('IMAGE')), 'the downloaded file must pass the header image rules');
        $r = MetaMediaUploader::upload($file, $this->company(), 'template-headers');
        $this->assertArrayNotHasKey('error', $r, json_encode($r));
        $this->assertSame('4::aW1hZ2U=', $r['handle']);
        Storage::disk('public')->assertExists($r['path']);
    }

    public static function links(): array
    {
        return [
            'plain png link'                  => ['https://8.8.8.8/banner.png', 'image/png'],
            'no extension in the link'        => ['https://8.8.8.8/media/abc123', 'image/png'],
            'signed link with a query string' => ['https://8.8.8.8/a/b/banner.png?X-Amz-Signature=abc&v=2', 'image/png'],
            'wrong content type from the CDN' => ['https://8.8.8.8/banner.png', 'application/octet-stream'],
        ];
    }
}
