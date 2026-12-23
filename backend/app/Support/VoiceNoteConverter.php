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
        $kept = str_contains($head, 'ogg') || str_contains($head, 'mp4') || str_contains($head, 'aac') || str_contains($head, 'mpeg') || str_contains($head, 'amr');
        $dir  = "wa-outbound/{$companyId}";

        if ($kept) {
            $ext  = str_contains($head, 'ogg') ? 'ogg' : (str_contains($head, 'mp4') || str_contains($head, 'aac') ? 'm4a' : (str_contains($head, 'amr') ? 'amr' : 'mp3'));
            $mime = str_contains($head, 'ogg') ? 'audio/ogg' : (str_contains($head, 'mp4') || str_contains($head, 'aac') ? 'audio/mp4' : (str_contains($head, 'amr') ? 'audio/amr' : 'audio/mpeg'));
            $path = $file->storeAs($dir, 'voice-' . bin2hex(random_bytes(8)) . ".{$ext}", 'public');
        } else {
            $tmp = tempnam(sys_get_temp_dir(), 'vn') . '.ogg';
            $cmd = escapeshellarg((string) env('FFMPEG_PATH', 'ffmpeg')) . ' -y -loglevel error -i ' . escapeshellarg($in) . ' -vn -c:a libopus -b:a 32k -ar 48000 -ac 1 -f ogg ' . escapeshellarg($tmp) . ' 2>&1';
            @exec($cmd, $out, $code);
            if ($code !== 0 || !is_file($tmp) || filesize($tmp) < 200) {
                @unlink($tmp);
                throw new \RuntimeException('This server cannot convert voice recordings yet (ffmpeg is not installed). Ask your admin, or attach an audio file instead.');
            }
            $path = $dir . '/voice-' . bin2hex(random_bytes(8)) . '.ogg';
            Storage::disk('public')->put($path, file_get_contents($tmp));
            @unlink($tmp);
            $ext = 'ogg'; $mime = 'audio/ogg';
        }

        $url = Storage::disk('public')->url($path);
        if (!preg_match('#^https?://#i', $url)) { $url = url($url); }

        return ['url' => $url, 'mime' => $mime, 'name' => "voice-note.{$ext}", 'size' => (int) Storage::disk('public')->size($path)];
    }
}
