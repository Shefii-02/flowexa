<?php

namespace App\Mcp\Registry;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * Turns a public https link into an uploaded file for a portal route that expects one (a template header image, an inbox attachment).
 * The server downloads the link itself, so it is refused unless it is https and resolves only to public addresses (never our own network),
 * and the file is capped. The temporary copy is deleted by the caller after the route has run.
 */
class RemoteFile
{
    public const MAX_BYTES = 16 * 1024 * 1024;

    /** The limit in force (a test lowers it instead of building a 16 MB body). */
    public static int $maxBytes = self::MAX_BYTES;

    /** True only when the host is a name / address that resolves to public IPs. */
    public static function publicHost(string $host): bool
    {
        if ($host === '' || strcasecmp($host, 'localhost') === 0) {
            return false;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: ?UploadedFile, 1: ?string} [file, error sentence] */
    public static function fetch(string $url, ?\App\Models\User $user = null): array
    {
        if (str_starts_with($url, StagedUpload::PREFIX)) {   // a file the AI app uploaded itself (request_file_upload)
            return $user ? StagedUpload::resolve($url, $user) : [null, 'An uploaded file can only be used by the person it was uploaded for.'];
        }
        $parts = parse_url(trim($url));
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return [null, 'The file link must be a public https link.'];
        }
        if (!self::publicHost((string) $parts['host'])) {
            return [null, 'That file link is not a public address, so it cannot be used.'];
        }
        try {
            $res = Http::timeout(30)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Teamzo/1.0)'])->get($url);
        } catch (\Throwable) {
            return [null, 'Could not download the file from that link.'];
        }
        if (!$res->successful()) {
            return [null, "The file link answered HTTP {$res->status()}. It must be a direct, public link to the file."];
        }
        $body = $res->body();
        if ($body === '') {
            return [null, 'The file link returned an empty file.'];
        }
        if (strlen($body) > self::$maxBytes) {
            return [null, 'The file is larger than 16 MB.'];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: 'application/octet-stream';
        if (str_starts_with($mime, 'text/html')) {
            return [null, 'The link points to a web page, not a file. Use a direct link to the image, video or document itself.'];
        }
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename((string) ($parts['path'] ?? ''))) ?: 'file';
        $tmp = tempnam(sys_get_temp_dir(), 'mcpfile_');
        file_put_contents($tmp, $body);

        return [new UploadedFile($tmp, mb_substr($name, 0, 120), $mime, null, true), null];
    }
}
