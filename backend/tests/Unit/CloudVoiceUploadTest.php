<?php

namespace Tests\Unit;

use App\Modules\Conversation\Http\Controllers\ConversationController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

/** A voice note goes to WhatsApp Cloud by media id (uploaded first), not by a link Meta has to fetch; if the upload is refused the caller falls back to the link. */
class CloudVoiceUploadTest extends TestCase
{
    private function upload(): mixed
    {
        $m = new ReflectionMethod(ConversationController::class, 'uploadAudioToMeta');
        $m->setAccessible(true);

        return $m->invoke((new \ReflectionClass(ConversationController::class))->newInstanceWithoutConstructor(), 'tok', '1234', 'https://app.test/storage/wa-outbound/9/voice-ab.ogg', 'audio/ogg', 'voice-note.ogg');
    }

    public function test_the_audio_is_uploaded_with_the_opus_type_and_its_media_id_returned(): void
    {
        Storage::fake('public'); Storage::disk('public')->put('wa-outbound/9/voice-ab.ogg', 'OggS-bytes');
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'MEDIA-77'], 200)]);

        $this->assertSame('MEDIA-77', $this->upload());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/1234/media') && str_contains($r->body(), 'audio/ogg; codecs=opus') && str_contains($r->body(), 'OggS-bytes'));
    }

    public function test_a_refused_upload_or_a_missing_file_returns_null_so_the_link_is_used(): void
    {
        Storage::fake('public');
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'bad']], 400)]);
        $this->assertNull($this->upload());                                   // file not on this disk
        Storage::disk('public')->put('wa-outbound/9/voice-ab.ogg', 'x');
        $this->assertNull($this->upload());                                   // Meta said no
    }
}
