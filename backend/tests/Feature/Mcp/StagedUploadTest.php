<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Registry\RemoteFile;
use App\Mcp\Registry\Resources;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A file that is not at a public link (on the person's computer, attached in the chat) reaches the connector in two steps the AI can do by itself:
 * request_file_upload → PUT the bytes to the returned one-time URL → pass files {"file": "upload:<token>"} to any action that takes a file.
 */
class StagedUploadTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private User $admin;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        $this->createCrmTables();
        $plan = $this->makePlan(['wa_cloud', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->admin = $this->makeUser($this->company, 'manager', ['probe.manage']);
        $this->other = $this->makeUser($this->company, 'manager', ['probe.manage']);
        Route::middleware('jwt.auth')->post('/api/v1/probe-upload/{id}/media', fn (Request $r, $id) => response()->json(['name' => $r->file('file')?->getClientOriginalName(), 'size' => $r->file('file')?->getSize(), 'mime' => $r->file('file')?->getMimeType()]));
        Resources::fake(['up.items' => ['label' => 'Uploads', 'module' => null, 'base' => '/api/v1/probe-upload', 'ops' => [], 'actions' => ['attach' => ['POST', '/{id}/media', 'write']], 'uploads' => ['attach' => ['file']]]]);
    }

    protected function tearDown(): void
    {
        RemoteFile::$maxBytes = RemoteFile::MAX_BYTES;
        Resources::fake(null);
        parent::tearDown();
    }

    private function token(User $u, array $scopes = ['teamzo.read', 'teamzo.write']): string { return $this->bearerFor($u, $scopes); }

    private function issue(string $bearer): array { return $this->toolJson($this->callTool($bearer, 'request_file_upload')); }

    private function upload(string $url, string $bytes, array $server = []): \Illuminate\Testing\TestResponse
    {
        return $this->call('PUT', parse_url($url, PHP_URL_PATH), [], [], [], $server + ['CONTENT_TYPE' => 'application/octet-stream'], $bytes);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(900, 500); imagefill($im, 0, 0, imagecolorallocate($im, 10, 100, 200));
        ob_start(); imagepng($im); return (string) ob_get_clean();
    }

    public function test_request_file_upload_returns_a_one_time_put_url_and_how_to_use_it(): void
    {
        $r = $this->issue($this->token($this->admin));
        $this->assertStringContainsString('/api/v1/mcp-uploads/', $r['upload_url']);
        $this->assertSame('PUT', $r['method']);
        $this->assertSame(900, $r['expires_in']);
        $this->assertStringStartsWith('upload:', $r['file_reference']);
        $this->assertStringContainsString($r['file_reference'], $r['use_as']);
        $this->assertStringContainsString('curl', $r['curl_example']);
    }

    public function test_a_read_only_connection_cannot_request_an_upload(): void
    {
        $this->assertNotSame('', $this->toolError($this->callTool($this->token($this->admin, ['teamzo.read']), 'request_file_upload')));
    }

    public function test_uploaded_bytes_reach_the_action_as_a_normal_file_upload(): void
    {
        $b = $this->token($this->admin);
        $r = $this->issue($b);
        $this->upload($r['upload_url'], $this->png(), ['HTTP_X_FILE_NAME' => 'summer banner.png'])->assertOk()->assertJsonPath('ok', true);
        $out = $this->toolJson($this->callTool($b, 'run_item_action', ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => $r['file_reference']]]));
        $this->assertSame('summer_banner.png', $out['data']['name']);
        $this->assertSame('image/png', $out['data']['mime']);
        $this->assertGreaterThan(100, $out['data']['size']);
    }

    public function test_the_same_upload_can_be_reused_until_it_expires_so_a_failed_attempt_can_be_retried(): void
    {
        $b = $this->token($this->admin);
        $r = $this->issue($b);
        $this->upload($r['upload_url'], $this->png(), ['HTTP_X_FILE_NAME' => 'a.png'])->assertOk();
        $args = ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => $r['file_reference']]];
        $this->assertSame('a.png', $this->toolJson($this->callTool($b, 'run_item_action', $args))['data']['name']);
        $this->assertSame('a.png', $this->toolJson($this->callTool($b, 'run_item_action', $args))['data']['name']);
    }

    public function test_a_reference_issued_to_one_person_is_useless_to_another(): void
    {
        $mine = $this->token($this->admin);
        $r = $this->issue($mine);
        $this->upload($r['upload_url'], $this->png())->assertOk();
        $err = $this->toolError($this->callTool($this->token($this->other), 'run_item_action', ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => $r['file_reference']]]));
        $this->assertStringContainsString('not found or has expired', $err);
    }

    public function test_using_a_reference_before_any_bytes_arrive_says_so(): void
    {
        $b = $this->token($this->admin);
        $r = $this->issue($b);
        $err = $this->toolError($this->callTool($b, 'run_item_action', ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => $r['file_reference']]]));
        $this->assertStringContainsString('no file was uploaded', $err);
    }

    public function test_an_unknown_expired_or_malformed_token_is_refused_at_the_upload_url(): void
    {
        $this->upload('/api/v1/mcp-uploads/' . str_repeat('a', 40), 'x')->assertNotFound();
        $this->upload('/api/v1/mcp-uploads/short', 'x')->assertNotFound();
        $r = $this->issue($this->token($this->admin));
        Cache::flush();   // the 15 minutes are up
        $this->upload($r['upload_url'], 'x')->assertNotFound();
    }

    public function test_an_empty_body_and_an_oversize_body_are_refused(): void
    {
        $r = $this->issue($this->token($this->admin));
        $this->upload($r['upload_url'], '')->assertStatus(422);
        RemoteFile::$maxBytes = 1024;
        $this->upload($r['upload_url'], str_repeat('a', 2048))->assertStatus(413);
    }

    public function test_a_second_upload_replaces_the_first(): void
    {
        $b = $this->token($this->admin);
        $r = $this->issue($b);
        $this->upload($r['upload_url'], 'first', ['HTTP_X_FILE_NAME' => 'one.txt'])->assertOk();
        $this->upload($r['upload_url'], 'second!', ['HTTP_X_FILE_NAME' => 'two.txt'])->assertOk();
        $out = $this->toolJson($this->callTool($b, 'run_item_action', ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => $r['file_reference']]]));
        $this->assertSame(['two.txt', 7], [$out['data']['name'], $out['data']['size']]);
    }

    public function test_a_plain_word_after_upload_colon_is_not_a_link_or_a_reference(): void
    {
        $err = $this->toolError($this->callTool($this->token($this->admin), 'run_item_action', ['resource' => 'up.items', 'action' => 'attach', 'id' => '4', 'files' => ['file' => 'upload:nope']]));
        $this->assertStringContainsString('not found or has expired', $err);
    }
}
