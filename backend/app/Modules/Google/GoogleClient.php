<?php

namespace App\Modules\Google;

use App\Models\GoogleIntegration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google OAuth + Sheets v4 + Drive v3, over plain HTTP (no SDK dependency). Per-company: each
 * company connects its own Google account, and its leads land in a Sheet in ITS Drive.
 *
 * Scopes: full `drive` (browse/upload/rename/delete anything in the connected account's own
 * Drive — not just files this app created) + `spreadsheets`. Full Drive access is a Google
 * "restricted scope": before going to production with real users, the OAuth consent screen
 * needs Google's verification (Cloud Console → OAuth consent screen → Data Access →
 * Add or remove scopes → submit for verification) or it stays capped at 100 test users.
 */
class GoogleClient
{
    public const SCOPES = [
        'https://www.googleapis.com/auth/drive',
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/calendar',
        'https://www.googleapis.com/auth/userinfo.email',
        'openid',
    ];

    /** The pseudo-id Drive uses for "My Drive" itself — the default browse root. */
    public const ROOT = 'root';

    public function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    // ── OAuth ────────────────────────────────────────────────────────────

    public function authUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'     => config('services.google.client_id'),
            'redirect_uri'  => config('services.google.redirect_uri'),
            'response_type' => 'code',
            'scope'         => implode(' ', self::SCOPES),
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $state,
        ]);
    }

    /** @return array{access_token:string, refresh_token:?string, expires_in:int, email:?string} */
    public function exchangeCode(string $code): array
    {
        $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code'          => $code,
            'client_id'     => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri'  => config('services.google.redirect_uri'),
            'grant_type'    => 'authorization_code',
        ]);
        if ($res->failed()) {
            throw new RuntimeException('Google token exchange failed: ' . ($res->json('error_description') ?? $res->body()));
        }
        $data = $res->json();
        return [
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? null,
            'expires_in'    => (int) ($data['expires_in'] ?? 3600),
            'email'         => $this->email($data['access_token']),
        ];
    }

    /** A valid access token for the integration, refreshing (and persisting) if it has expired. */
    public function token(GoogleIntegration $i): string
    {
        if (!$i->tokenExpired()) {
            return $i->access_token;
        }
        if (!$i->refresh_token) {
            throw new RuntimeException('Google connection expired and cannot be refreshed — reconnect the account.');
        }

        $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id'     => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $i->refresh_token,
            'grant_type'    => 'refresh_token',
        ]);
        if ($res->failed()) {
            $i->update(['is_active' => false, 'last_error' => 'token refresh failed']);
            throw new RuntimeException('Google token refresh failed — reconnect the account.');
        }
        $data = $res->json();
        $i->update([
            'access_token'     => $data['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($data['expires_in'] ?? 3600)),
            'is_active'        => true,
            'last_error'       => null,
        ]);
        return $data['access_token'];
    }

    private function email(string $accessToken): ?string
    {
        $res = Http::withToken($accessToken)->get('https://www.googleapis.com/oauth2/v3/userinfo');
        return $res->ok() ? $res->json('email') : null;
    }

    // ── Drive ────────────────────────────────────────────────────────────

    /** @return array{id:string, url:string} */
    public function createFolder(GoogleIntegration $i, string $name, ?string $parentId = null): array
    {
        $meta = ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder'];
        if ($parentId) {
            $meta['parents'] = [$parentId];
        }
        $res = Http::withToken($this->token($i))->post('https://www.googleapis.com/drive/v3/files', $meta);
        $this->guard($res, 'create Drive folder');
        $id = $res->json('id');
        return ['id' => $id, 'url' => "https://drive.google.com/drive/folders/{$id}"];
    }

    /**
     * Find a folder by exact name directly under $parentId, or create it.
     * Used for day-based subfolders (e.g. HR attendance selfies) where a
     * fresh check-then-create is cheap and avoids caching a folder id that
     * could go stale (renamed/trashed on the Google side).
     *
     * @return array{id:string, url:string}
     */
    public function findOrCreateFolder(GoogleIntegration $i, string $name, string $parentId): array
    {
        $q = "mimeType='application/vnd.google-apps.folder' and trashed=false and name='"
            . str_replace("'", "\\'", $name) . "' and '{$parentId}' in parents";

        $res = Http::withToken($this->token($i))->get('https://www.googleapis.com/drive/v3/files', [
            'q'      => $q,
            'fields' => 'files(id,name)',
            'pageSize' => 1,
        ]);
        $this->guard($res, 'look up Drive folder');

        $existing = $res->json('files.0.id');
        if ($existing) {
            return ['id' => $existing, 'url' => "https://drive.google.com/drive/folders/{$existing}"];
        }

        return $this->createFolder($i, $name, $parentId);
    }

    private function moveToFolder(GoogleIntegration $i, string $fileId, string $folderId): void
    {
        Http::withToken($this->token($i))
            ->patch("https://www.googleapis.com/drive/v3/files/{$fileId}?addParents={$folderId}&removeParents=root", []);
    }

    /** Rename a file or folder (Drive's own "edit" — content editing is left to Google's own apps). */
    public function renameFile(GoogleIntegration $i, string $fileId, string $newName): array
    {
        $res = Http::withToken($this->token($i))
            ->patch("https://www.googleapis.com/drive/v3/files/{$fileId}?fields=id,name,mimeType", ['name' => $newName]);
        $this->guard($res, 'rename Drive file');
        return ['id' => $res->json('id'), 'name' => $res->json('name')];
    }

    /** Move to Drive's own Trash (recoverable from drive.google.com — safer than a hard delete). */
    public function trashFile(GoogleIntegration $i, string $fileId): void
    {
        $res = Http::withToken($this->token($i))
            ->patch("https://www.googleapis.com/drive/v3/files/{$fileId}", ['trashed' => true]);
        $this->guard($res, 'delete Drive file');
    }

    /**
     * Upload a file into the integration's Drive folder and make it link-viewable.
     * @return array{id:string, name:string, mime:string, size:int, view_url:string, download_url:string, thumbnail:?string}
     */
    public function uploadFile(GoogleIntegration $i, string $contents, string $name, string $mime, ?string $folderId): array
    {
        $meta = ['name' => $name, 'mimeType' => $mime];
        if ($folderId) {
            $meta['parents'] = [$folderId];
        }

        $boundary = 'wgt' . bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\n"
              . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
              . json_encode($meta) . "\r\n"
              . "--{$boundary}\r\n"
              . "Content-Type: {$mime}\r\n\r\n"
              . $contents . "\r\n"
              . "--{$boundary}--";

        $res = Http::withToken($this->token($i))
            ->withBody($body, "multipart/related; boundary={$boundary}")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,mimeType,size,thumbnailLink,webViewLink');
        $this->guard($res, 'upload file to Drive');
        $id = $res->json('id');

        // Anyone-with-the-link can view — needed for the listing image to render on a public site.
        Http::withToken($this->token($i))->post("https://www.googleapis.com/drive/v3/files/{$id}/permissions", [
            'role' => 'reader', 'type' => 'anyone',
        ]);

        return [
            'id'           => $id,
            'name'         => $res->json('name') ?? $name,
            'mime'         => $res->json('mimeType') ?? $mime,
            'size'         => (int) ($res->json('size') ?? strlen($contents)),
            'view_url'     => $res->json('webViewLink') ?? "https://drive.google.com/file/d/{$id}/view",
            // A hotlink usable directly in an <img>/<video> src.
            'download_url' => "https://drive.google.com/uc?export=view&id={$id}",
            'thumbnail'    => $res->json('thumbnailLink'),
        ];
    }

    /**
     * List the contents of a Drive folder (default: "My Drive" root) — or search by name across
     * the whole Drive when $search is given. Folders sort first, then most recently modified.
     */
    public function listFiles(GoogleIntegration $i, ?string $folderId = null, int $limit = 100, ?string $search = null): array
    {
        if ($search) {
            $q = "trashed=false and name contains '" . str_replace("'", "\\'", $search) . "'";
        } else {
            $q = "'" . ($folderId ?: self::ROOT) . "' in parents and trashed=false";
        }

        $res = Http::withToken($this->token($i))->get('https://www.googleapis.com/drive/v3/files', [
            'q'        => $q,
            'orderBy'  => 'folder,modifiedTime desc',
            'pageSize' => min($limit, 200),
            'fields'   => 'files(id,name,mimeType,size,thumbnailLink,webViewLink,createdTime,modifiedTime,parents)',
        ]);
        $this->guard($res, 'list Drive files');

        return collect($res->json('files') ?? [])->map(fn ($f) => [
            'id'           => $f['id'],
            'name'         => $f['name'] ?? null,
            'mime'         => $f['mimeType'] ?? null,
            'is_folder'    => ($f['mimeType'] ?? null) === 'application/vnd.google-apps.folder',
            'size'         => (int) ($f['size'] ?? 0),
            'view_url'     => $f['webViewLink'] ?? null,
            'download_url' => "https://drive.google.com/uc?export=view&id={$f['id']}",
            'thumbnail'    => $f['thumbnailLink'] ?? null,
            'created_at'   => $f['createdTime'] ?? null,
            'modified_at'  => $f['modifiedTime'] ?? null,
        ])->all();
    }

    // ── Sheets ───────────────────────────────────────────────────────────

    /** @return array{id:string, url:string} */
    public function createSpreadsheet(GoogleIntegration $i, string $title, ?string $folderId, array $header): array
    {
        $res = Http::withToken($this->token($i))->post('https://sheets.googleapis.com/v4/spreadsheets', [
            'properties' => ['title' => $title],
        ]);
        $this->guard($res, 'create spreadsheet');
        $id  = $res->json('spreadsheetId');
        $url = $res->json('spreadsheetUrl');

        if ($folderId) {
            $this->moveToFolder($i, $id, $folderId);
        }
        $this->appendRows($i, $id, [$header]);

        return ['id' => $id, 'url' => $url];
    }

    public function appendRows(GoogleIntegration $i, string $spreadsheetId, array $rows): void
    {
        if (empty($rows)) {
            return;
        }
        $res = Http::withToken($this->token($i))->post(
            "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/A1:append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS",
            ['values' => $rows],
        );
        $this->guard($res, 'append rows');
    }

    /** Append one row and return the sheet row number it landed on (0 when Google does not say). */
    public function appendRow(GoogleIntegration $i, string $spreadsheetId, array $row): int
    {
        $res = Http::withToken($this->token($i))->post(
            "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/A1:append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS",
            ['values' => [$row]],
        );
        $this->guard($res, 'append row');
        return preg_match('/[A-Z]+(\d+)(?::[A-Z]+\d+)?$/', (string) $res->json('updates.updatedRange'), $m) ? (int) $m[1] : 0;
    }

    /** Overwrite one existing row (1-based) in place. */
    public function updateRow(GoogleIntegration $i, string $spreadsheetId, int $row, array $values): void
    {
        $res = Http::withToken($this->token($i))->put(
            "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/A{$row}?valueInputOption=USER_ENTERED",
            ['values' => [$values]],
        );
        $this->guard($res, 'update row');
    }

    /** Clear the sheet and write every row (header first) from A1. */
    public function writeAll(GoogleIntegration $i, string $spreadsheetId, array $rows): void
    {
        $this->guard(Http::withToken($this->token($i))->post("https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/A:ZZ:clear", (object) []), 'clear sheet');
        if (!$rows) { return; }
        $res = Http::withToken($this->token($i))->put("https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/A1?valueInputOption=USER_ENTERED", ['values' => array_values($rows)]);
        $this->guard($res, 'write sheet');
    }

    // ── Calendar ─────────────────────────────────────────────────────────
    // Booking itself never depends on this — CalendarService always writes the local
    // calendar_events row first and treats every call here as a best-effort mirror, so a
    // missing/expired Calendar scope (e.g. a company that connected before this scope existed)
    // degrades to "not synced to Google" rather than blocking the booking.

    /** @return array{id:string, html_link:?string, meet_link:?string} */
    public function createEvent(GoogleIntegration $i, array $data): array
    {
        $calendarId = rawurlencode($i->calendar_id ?: 'primary');
        $body = $this->eventBody($data);

        $res = Http::withToken($this->token($i))->post(
            "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events?conferenceDataVersion=1&sendUpdates=all",
            $body,
        );
        $this->guard($res, 'create calendar event');

        return [
            'id'        => $res->json('id'),
            'html_link' => $res->json('htmlLink'),
            'meet_link' => $res->json('conferenceData.entryPoints.0.uri') ?? $res->json('hangoutLink'),
        ];
    }

    public function updateEvent(GoogleIntegration $i, string $eventId, array $data): void
    {
        $calendarId = rawurlencode($i->calendar_id ?: 'primary');
        $res = Http::withToken($this->token($i))->patch(
            "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}?sendUpdates=all",
            $this->eventBody($data),
        );
        $this->guard($res, 'update calendar event');
    }

    public function deleteEvent(GoogleIntegration $i, string $eventId): void
    {
        $calendarId = rawurlencode($i->calendar_id ?: 'primary');
        $res = Http::withToken($this->token($i))
            ->delete("https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}?sendUpdates=all");
        // Google returns 410 Gone if it was already deleted on the Google side — not an error for us.
        if ($res->failed() && $res->status() !== 410 && $res->status() !== 404) {
            $this->guard($res, 'delete calendar event');
        }
    }

    /** Busy blocks on the connected calendar between $timeMin and $timeMax (both ISO-8601), for conflict checks before booking. */
    public function freeBusy(GoogleIntegration $i, string $timeMin, string $timeMax): array
    {
        $calendarId = $i->calendar_id ?: 'primary';
        $res = Http::withToken($this->token($i))->post('https://www.googleapis.com/calendar/v3/freeBusy', [
            'timeMin' => $timeMin,
            'timeMax' => $timeMax,
            'items'   => [['id' => $calendarId]],
        ]);
        $this->guard($res, 'check calendar availability');

        return $res->json("calendars.{$calendarId}.busy") ?? [];
    }

    /**
     * @param array{title:string, description:?string, location:?string, starts_at:string,
     *   ends_at:string, timezone:string, attendee_email:?string, want_meet_link:?bool} $data
     */
    private function eventBody(array $data): array
    {
        $body = [
            'summary'     => $data['title'],
            'description' => $data['description'] ?? '',
            'location'    => $data['location'] ?? null,
            'start'       => ['dateTime' => $data['starts_at'], 'timeZone' => $data['timezone']],
            'end'         => ['dateTime' => $data['ends_at'], 'timeZone' => $data['timezone']],
        ];
        if (!empty($data['attendee_email'])) {
            $body['attendees'] = [['email' => $data['attendee_email']]];
        }
        if (!empty($data['want_meet_link'])) {
            $body['conferenceData'] = [
                'createRequest' => ['requestId' => bin2hex(random_bytes(8)), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']],
            ];
        }
        return $body;
    }

    private function guard(\Illuminate\Http\Client\Response $res, string $what): void
    {
        if ($res->failed()) {
            throw new RuntimeException("Google API — failed to {$what}: " . ($res->json('error.message') ?? $res->body()));
        }
    }
}
