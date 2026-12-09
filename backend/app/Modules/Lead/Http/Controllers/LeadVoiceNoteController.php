<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Voice notes on a lead: recorded in the browser / app, stored privately, shown on the lead's timeline with a play button. */
class LeadVoiceNoteController extends Controller
{
    private function lead(int $id): Lead
    {
        $u = auth()->user();
        $l = Lead::where('company_id', $u->company_id)->findOrFail($id);
        abort_unless($u->hasPermission('leads.view_all') || in_array((int) $l->assigned_to, array_map('intval', $u->leadOwnerIds()), true), 403, 'This lead is not yours.');
        return $l;
    }

    // POST /leads/{lead}/voice-notes  multipart: audio, seconds
    public function store(Request $r, int $lead): JsonResponse
    {
        $r->validate(['audio' => 'required|file|max:8192|mimetypes:audio/webm,audio/ogg,audio/mpeg,audio/mp4,audio/x-m4a,audio/wav,audio/x-wav,video/webm,application/octet-stream', 'seconds' => 'nullable|integer|min:0|max:900']);
        $l = $this->lead($lead);
        $ext = $r->file('audio')->guessExtension() ?: 'webm';
        $path = $r->file('audio')->storeAs("lead-voice/{$l->company_id}", $l->id . '-' . now()->format('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $ext, 'local');
        $ev = LeadEvent::create(['lead_id' => $l->id, 'company_id' => $l->company_id, 'user_id' => auth()->id(), 'event' => 'voice_note', 'payload' => ['path' => $path, 'seconds' => (int) $r->input('seconds', 0), 'mime' => $r->file('audio')->getClientMimeType()]]);
        return response()->json(['message' => 'Voice note saved.', 'event_id' => $ev->id], 201);
    }

    // GET /leads/{lead}/voice-notes/{event} — the audio, for the timeline player
    public function show(int $lead, int $event)
    {
        $l = $this->lead($lead);
        $ev = LeadEvent::where('lead_id', $l->id)->where('event', 'voice_note')->findOrFail($event);
        $path = $ev->payload['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, 'voice-note.' . pathinfo($path, PATHINFO_EXTENSION), ['Content-Type' => $ev->payload['mime'] ?? 'audio/webm']);
    }
}
