<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * A voice note recorded in the browser → a file WhatsApp accepts. Chrome / Edge / Firefox record WebM, which neither WhatsApp Cloud nor the phone app
 * plays; it is converted to Ogg/Opus with ffmpeg. Safari already records MP4/AAC and Firefox Ogg/Opus — those are kept as they are.
 */
class VoiceNoteConverter
{
    /** @return array{url: string, mime: string, name: string, size: int}  the stored copy on the public disk
     *  @throws \RuntimeException with a sentence to show the person */
    public static function store(UploadedFile $file, int $companyId): array
    {
        $in   = (string) $file->getRealPath();
        $head = strtolower((string) ($file->getClientMimeType() ?: $file->getMimeType()));
        $dir  = "wa-outbound/{$companyId}";
        $name = 'voice-' . bin2hex(random_bytes(8));

        // Already Ogg/Opus (Firefox) — exactly what WhatsApp wants, keep it. Everything else (Chrome's MP4/AAC "m4a" and WebM, Safari's MP4) is
        // converted: only Ogg/Opus goes out as a real voice message (mic bubble, waveform), an .m4a goes out as a plain audio file at best.
        if (str_contains($head, 'ogg')) {
            $path = $file->storeAs($dir, "{$name}.ogg", 'public');
            $ext = 'ogg'; $mime = 'audio/ogg';
        } else {
            $tmp = tempnam(sys_get_temp_dir(), 'vn') . '.ogg';
            $cmd = escapeshellarg((string) env('FFMPEG_PATH', 'ffmpeg')) . ' -y -loglevel error -i ' . escapeshellarg($in)
                . ' -vn -c:a libopus -b:a 32k -ar 48000 -ac 1 -application voip -f ogg ' . escapeshellarg($tmp) . ' 2>&1';
            @exec($cmd, $out, $code);
            if ($code === 0 && is_file($tmp) && filesize($tmp) >= 200) {
                Storage::disk('public')->put($dir . "/{$name}.ogg", file_get_contents($tmp));
                $path = $dir . "/{$name}.ogg"; $ext = 'ogg'; $mime = 'audio/ogg';
            } elseif (str_contains($head, 'mp4') || str_contains($head, 'aac') || str_contains($head, 'mpeg') || str_contains($head, 'amr')) {
                // no ffmpeg here: the file is still something WhatsApp Cloud accepts, so send it as it is (as an audio file, not a voice message)
                $ext  = str_contains($head, 'mpeg') ? 'mp3' : (str_contains($head, 'amr') ? 'amr' : 'm4a');
                $mime = str_contains($head, 'mpeg') ? 'audio/mpeg' : (str_contains($head, 'amr') ? 'audio/amr' : 'audio/mp4');
                $path = $file->storeAs($dir, "{$name}.{$ext}", 'public');
            } else {
                @unlink($tmp);
                throw new \RuntimeException('This server cannot convert voice recordings yet (ffmpeg is not installed). Ask your admin, or attach an audio file instead.');
            }
            @unlink($tmp);
        }

        $url = Storage::disk('public')->url($path);
        if (!preg_match('#^https?://#i', $url)) { $url = url($url); }

        return ['url' => $url, 'mime' => $mime, 'name' => "voice-note.{$ext}", 'size' => (int) Storage::disk('public')->size($path)];
    }
}
