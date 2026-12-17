<?php

namespace App\Modules\WaChat\Jobs;

use App\Modules\WaChat\Models\WaExportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Runs one {@see WaExportJob} against the WhatsApp Chat (open-wa) gateway and
 * writes the resulting CSV. Queued so a slow gateway never blocks the request —
 * the row is created "processing" by the controller, and the front-end polls
 * the job list until it flips to "done" / "failed".
 */
class RunWaExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries   = 1;

    public function __construct(public int $exportJobId)
    {
    }

    public function handle(): void
    {
        $job = WaExportJob::find($this->exportJobId);
        if (!$job || $job->status !== 'processing') {
            return;
        }

        try {
            [$csv, $rowCount, $slug] = $this->build($job);
            $url = \App\Support\NodeFileStore::put($csv, (int) $job->company_id, 'exports', "{$job->id}_{$slug}.csv", 'text/csv');

            $job->update([
                'status'    => 'done',
                'file_url'  => $url,
                'row_count' => $rowCount,
            ]);
        } catch (Throwable $e) {
            report($e);
            $job->update([
                'status'        => 'failed',
                'error_message' => mb_substr($e->getMessage() ?: class_basename($e), 0, 300),
            ]);
        }
    }

    /** Framework-level failure (timeout / OOM / release exhausted) — never leave the row hanging. */
    public function failed(Throwable $e): void
    {
        WaExportJob::where('id', $this->exportJobId)
            ->where('status', 'processing')
            ->update([
                'status'        => 'failed',
                'error_message' => mb_substr($e->getMessage() ?: class_basename($e), 0, 300),
            ]);
    }

    // ── building ─────────────────────────────────────────────────────────────

    /** @return array{0:string,1:int,2:string} [csv, rowCount, fileSlug] */
    private function build(WaExportJob $job): array
    {
        $session = $job->session_id;
        $filters = $job->filters ?? [];

        return match ($job->export_type) {
            'contact_list' => $this->contacts($session),
            'group_list', 'group_participants' => $this->groups($session, (bool) ($filters['include_participants'] ?? false)),
            'label_chats'   => $this->labelChats($session, (string) ($filters['label_id'] ?? '')),
            'group_members' => $this->groupMembers($session, (string) ($filters['group_id'] ?? '')),
            default        => isset($filters['session_ids']) ? $this->chatsMany((array) $filters['session_ids'], (bool) ($filters['resolve_hidden'] ?? false), (int) $job->company_id) : $this->chats($session),
        };
    }

    private function chats(string $session): array
    {
        $rows = $this->rows("/sessions/{$session}/chats");
        return [$this->csv(['id', 'name', 'isGroup', 'unreadCount', 'lastMessage'], $rows), count($rows), 'chats'];
    }

    /**
     * Chats of one or several numbers in ONE file. With $resolve, every hidden privacy id (…@lid) gets its real number — first from a contact we
     * already know, then live from the gateway — in its own column, next to the hidden id. Read-only: no contact is changed.
     * @param string[] $sessions gateway session names
     */
    private function chatsMany(array $sessions, bool $resolve, int $companyId): array
    {
        $labels = \App\Modules\WaChat\Models\WahaSession::where('company_id', $companyId)->whereIn('session_name', $sessions)->pluck('display_name', 'session_name')->all();
        $rows = [];
        foreach ($sessions as $session) {
            $chats = array_values(array_filter($this->rows("/sessions/{$session}/chats", 60), 'is_array'));
            $known = $resolve ? $this->knownNumbers($companyId, $chats) : [];
            $live = $resolve ? $this->liveNumbers($session, array_diff($this->hiddenIds($chats), array_keys($known))) : [];
            foreach ($chats as $c) {
                $id = (string) ($c['id'] ?? '');
                if ($id === '') continue;
                [$user, $server] = array_pad(explode('@', $id, 2), 2, '');
                $server = strtolower($server);
                $real = ''; $hidden = ''; $status = 'n/a';
                $type = in_array($server, ['c.us', 's.whatsapp.net', 'lid'], true) ? 'person' : ($server === 'g.us' ? 'group' : 'other');
                if ($type === 'person' && $server !== 'lid') { $status = 'visible'; $real = preg_replace('/\D+/', '', $user); }
                if ($type === 'person' && $server === 'lid') {
                    $hidden = $id;
                    $real = $known[$id] ?? $live[$id] ?? '';
                    $status = $real !== '' ? 'resolved' : ($resolve ? 'hidden' : 'hidden (not looked up)');
                }
                $rows[] = [
                    'session' => $labels[$session] ?? $session, 'chat_id' => $id, 'name' => $c['name'] ?? '', 'type' => $type,
                    'number_status' => $status, 'real_number' => $real, 'hidden_id' => $hidden,
                    'unreadCount' => $c['unreadCount'] ?? '', 'lastMessage' => $c['lastMessage'] ?? '',
                ];
            }
        }

        return [$this->csv(['session', 'chat_id', 'name', 'type', 'number_status', 'real_number', 'hidden_id', 'unreadCount', 'lastMessage'], $rows), count($rows), 'chats'];
    }

    /** @return string[] the privacy ids among these chats */
    private function hiddenIds(array $chats): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($c) => str_ends_with((string) ($c['id'] ?? ''), '@lid') ? (string) $c['id'] : null, $chats))));
    }

    /** Real numbers we already hold on a contact, by privacy id. @return array<string,string> */
    private function knownNumbers(int $companyId, array $chats): array
    {
        $ids = $this->hiddenIds($chats);
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            \App\Models\Contact::where('company_id', $companyId)->whereIn('wa_id', $chunk)->get(['id', 'wa_id', 'phone'])
                ->each(function ($c) use (&$out) { if ($c->phoneLooksReal()) $out[(string) $c->wa_id] = preg_replace('/\D+/', '', (string) $c->phone); });
        }

        return $out;
    }

    /** Asks the gateway for the real number behind each privacy id, 10 at a time. @return array<string,string> */
    private function liveNumbers(string $session, array $ids): array
    {
        $ids = array_slice(array_values($ids), 0, 2000);   // a hard ceiling so one export cannot run for ever
        $job = WaExportJob::find($this->exportJobId);
        $key = (string) (optional($job?->company)->wa_chat_token ?? '');
        $base = rtrim((string) config('services.open_wa.base_url'), '/');
        $out = [];
        foreach (array_chunk($ids, 10) as $chunk) {
            $responses = Http::pool(fn ($pool) => array_map(
                fn ($id) => $pool->as($id)->withHeaders(['X-API-Key' => $key])->timeout(8)->connectTimeout(4)->get("{$base}/sessions/{$session}/contacts/" . rawurlencode($id) . '/phone'),
                $chunk,
            ));
            foreach ($responses as $id => $res) {
                if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                    $d = preg_replace('/\D+/', '', (string) $res->json('phone'));
                    if (strlen($d) >= 7 && strlen($d) <= 15) $out[(string) $id] = $d;
                }
            }
        }

        return $out;
    }

    private function contacts(string $session): array
    {
        $rows = array_values(array_filter(
            $this->rows("/sessions/{$session}/contacts", 60),
            fn ($c) => is_array($c) && (($c['isMyContact'] ?? false) === true || filled($c['name'] ?? null)),
        ));
        return [$this->csv(['number', 'name', 'pushName', 'isMyContact', 'isBlocked'], $rows), count($rows), 'contacts'];
    }

    private function groups(string $session, bool $withParticipants): array
    {
        $groups = $this->rows("/sessions/{$session}/groups", 60);

        if (!$withParticipants) {
            return [$this->csv(['id', 'name', 'participantsCount'], $groups), count($groups), 'groups'];
        }

        $participants = [];
        foreach ($groups as $group) {
            $gid = $group['id'] ?? '';
            if (!$gid) continue;

            $detail = $this->gateway()->timeout(60)
                ->get("/sessions/{$session}/groups/" . rawurlencode($gid))
                ->json();
            $detail = is_array($detail) ? $detail : [];

            foreach (($detail['participants'] ?? []) as $p) {
                $participants[] = [
                    'group_id'     => $gid,
                    'group_name'   => $group['name'] ?? '',
                    'number'       => $p['number'] ?? $p['id'] ?? '',
                    'name'         => $p['name'] ?? '',
                    'isAdmin'      => $p['isAdmin'] ?? false,
                    'isSuperAdmin' => $p['isSuperAdmin'] ?? false,
                ];
            }
        }

        return [
            $this->csv(['group_id', 'group_name', 'number', 'name', 'isAdmin', 'isSuperAdmin'], $participants),
            count($participants),
            'group_participants',
        ];
    }

    /** The chats under one WhatsApp label. */
    private function labelChats(string $session, string $labelId): array
    {
        if ($labelId === '') throw new \RuntimeException('No label was given.');
        $rows = $this->rows("/sessions/{$session}/labels/" . rawurlencode($labelId) . '/chats', 60);
        $rows = array_map(fn ($r) => is_array($r) ? $r + ['label_id' => $labelId] : $r, $rows);

        return [$this->csv(['label_id', 'id', 'name', 'isGroup', 'kind', 'unreadCount', 'lastMessage'], $rows), count($rows), 'label_chats'];
    }

    /** The members of one group. */
    private function groupMembers(string $session, string $groupId): array
    {
        if ($groupId === '') throw new \RuntimeException('No group was given.');
        $res = $this->gateway()->timeout(60)->get("/sessions/{$session}/groups/" . rawurlencode($groupId));
        if ($res->failed()) throw new \RuntimeException("Gateway returned {$res->status()} for that group");
        $detail = (array) ($res->json('data') ?? $res->json());
        $rows = [];
        foreach ((array) ($detail['participants'] ?? []) as $p) {
            $rows[] = [
                'group_id' => $groupId, 'group_name' => $detail['name'] ?? '', 'number' => $p['number'] ?? $p['id'] ?? '', 'name' => $p['name'] ?? '',
                'isAdmin' => $p['isAdmin'] ?? false, 'isSuperAdmin' => $p['isSuperAdmin'] ?? false,
            ];
        }

        return [$this->csv(['group_id', 'group_name', 'number', 'name', 'isAdmin', 'isSuperAdmin'], $rows), count($rows), 'group_members'];
    }

    // ── gateway / csv helpers ────────────────────────────────────────────────

    private function gateway(): PendingRequest
    {
        $job    = WaExportJob::find($this->exportJobId);
        $base   = rtrim((string) config('services.open_wa.base_url'), '/');
        $apiKey = (string) (optional($job?->company)->wa_chat_token ?? '');

        return Http::baseUrl($base)
            ->withHeaders(['X-API-Key' => $apiKey])
            ->timeout(30)
            ->connectTimeout(10);
    }

    private function rows(string $path, int $timeout = 30): array
    {
        $res = $this->gateway()->timeout($timeout)->get($path);

        if ($res->failed()) {
            throw new \RuntimeException("Gateway returned {$res->status()} for {$path}");
        }

        $body = $res->json();
        if (is_array($body) && array_is_list($body)) return $body;
        if (is_array($body) && isset($body['data']) && is_array($body['data'])) return $body['data'];

        return [];
    }

    private function csv(array $headers, array $rows): string
    {
        $lines = [implode(',', $headers)];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $line = [];
            foreach ($headers as $h) {
                $val    = $row[$h] ?? '';
                $val    = is_bool($val) ? ($val ? 'Yes' : 'No') : (is_array($val) ? json_encode($val) : (string) $val);
                $line[] = '"' . str_replace('"', '""', $val) . '"';
            }
            $lines[] = implode(',', $line);
        }

        return implode("\n", $lines);
    }
}
