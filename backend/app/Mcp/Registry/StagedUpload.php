<?php

namespace App\Mcp\Registry;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A file that is not at a public link (on the person's computer, attached in a chat) reaches the connector in two steps the AI app can take by itself:
 *   1. request_file_upload  → a one-time URL and a reference "upload:<token>"
 *   2. the bytes are PUT to that URL (a plain `curl -T file`), then the reference is passed as files {"file": "upload:<token>"}.
 * The token is the credential (40 random characters, tied to the person it was issued to, valid 15 minutes). The bytes sit on the private disk and stay
 * usable until the token expires, so a failed attempt (Meta refusing the image, say) can be retried without uploading again.
 */
class StagedUpload
{
    public const PREFIX = 'upload:';
    public const TTL = 900;   // seconds
    private const DIR = 'mcp-uploads';

    public static function validToken(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{40}$/', $token);
    }

    /** @return array{token:string,url:string,reference:string,expires_in:int} */
    public static function issue(User $user): array
    {
        self::sweep();
        $token = Str::random(40);
        Cache::put(self::key($token), ['user_id' => (int) $user->id, 'company_id' => (int) $user->company_id, 'path' => null, 'name' => null], self::TTL);

        return ['token' => $token, 'url' => url('/api/v1/mcp-uploads/' . $token), 'reference' => self::PREFIX . $token, 'expires_in' => self::TTL];
    }

    /** Store the bytes for an issued token (a second upload replaces the first). @return array{0:?array,1:?int,2:?string} [result, HTTP status when refused, error sentence] */
    public static function receive(string $token, string $bytes, ?string $name): array
    {
        $meta = self::validToken($token) ? Cache::get(self::key($token)) : null;
        if (!$meta) {
            return [null, 404, 'This upload link is not valid or has expired. Ask for a new one with request_file_upload.'];
        }
        if ($bytes === '') {
            return [null, 422, 'The upload was empty — send the file itself as the request body.'];
        }
        if (strlen($bytes) > RemoteFile::$maxBytes) {
            return [null, 413, 'The file is larger than 16 MB.'];
        }
        $name = self::cleanName($name);
        $path = self::DIR . '/' . $token;
        Storage::disk('local')->put($path, $bytes);
        Cache::put(self::key($token), ['path' => $path, 'name' => $name] + $meta, self::TTL);

        return [['name' => $name, 'size' => strlen($bytes)], null, null];
    }

    /**
     * Turn "upload:<token>" into a temporary UploadedFile for one action. The temp copy is the caller's to delete; the staged bytes stay until expiry.
     * @return array{0: ?UploadedFile, 1: ?string} [file, error sentence]
     */
    public static function resolve(string $reference, User $user): array
    {
        $token = substr($reference, strlen(self::PREFIX));
        $meta = self::validToken($token) ? Cache::get(self::key($token)) : null;
        // someone else's token looks exactly like a missing one
        if (!$meta || (int) $meta['user_id'] !== (int) $user->id || (int) $meta['company_id'] !== (int) $user->company_id) {
            return [null, 'That upload was not found or has expired. Ask for a new one with request_file_upload.'];
        }
        if (empty($meta['path']) || !Storage::disk('local')->exists($meta['path'])) {
            return [null, 'That upload link was issued, but no file was uploaded to it yet. PUT the file to the upload_url first.'];
        }
        $body = Storage::disk('local')->get($meta['path']);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: 'application/octet-stream';
        $tmp = tempnam(sys_get_temp_dir(), 'mcpfile_');
        file_put_contents($tmp, $body);

        return [new UploadedFile($tmp, $meta['name'] ?: 'file', $mime, null, true), null];
    }

    /** Staged files older than an hour are removed whenever a new upload is requested. */
    private static function sweep(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIR) as $f) {
            if ($disk->lastModified($f) < now()->subHour()->getTimestamp()) { $disk->delete($f); }
        }
    }

    private static function cleanName(?string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename(trim((string) $name))) ?: 'file';

        return mb_substr($name, 0, 120);
    }

    private static function key(string $token): string { return 'mcp-upload:' . $token; }
}
