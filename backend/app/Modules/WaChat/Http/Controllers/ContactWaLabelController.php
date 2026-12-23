<?php

namespace App\Modules\WaChat\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Services\WaLabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The WhatsApp labels of a contact's chat, per WA Chat session (number):
 *   GET  /contacts/{contact}/wa-labels                 every session the contact has a chat in → that session's labels and the ones the chat carries
 *   POST /contacts/{contact}/wa-labels {session_id, label_ids[], new_names[]?}   make the chat carry exactly these labels (new names are created first)
 * Changes go straight to WhatsApp through the chat gateway. Teamzo's own contact labels and the lead categories are separate (see the lead page).
 */
class ContactWaLabelController extends Controller
{
    public function __construct(private readonly WaLabelService $labels) {}

    private function contact(int $id): Contact
    {
        return Contact::where('company_id', auth()->user()->company_id)->findOrFail($id);
    }

    public function index(int $contact): JsonResponse
    {
        $u = auth()->user();
        $c = $this->contact($contact);
        if (!$u->company?->wa_chat_token || !config('services.open_wa.base_url')) {
            return response()->json(['available' => false, 'sessions' => [], 'message' => 'WhatsApp Chat is not set up for this company.']);
        }

        $out = [];
        foreach (WahaSession::where('company_id', $u->company_id)->orderBy('id')->limit(8)->get() as $s) {
            $row = ['session' => ['id' => $s->id, 'name' => $s->shownName(), 'status' => $s->status], 'chat_id' => null, 'labels' => [], 'applied' => [], 'error' => null];
            try {
                $found = $this->labels->findChat($u->company, $s, $c);
                if ($found === null) { continue; }           // this contact has no chat on that number — nothing to label there
                [$chatId, $applied] = $found;
                $row['chat_id'] = $chatId;
                $row['labels'] = $this->labels->labels($u->company, $s);
                $row['applied'] = array_column($applied, 'id');
            } catch (WaChatGatewayException $e) {
                $row['error'] = $e->getMessage();
            } catch (\Throwable) {
                $row['error'] = 'Could not reach the WhatsApp gateway.';
            }
            $out[] = $row;
        }

        return response()->json(['available' => true, 'sessions' => $out]);
    }

    public function sync(Request $request, int $contact): JsonResponse
    {
        $d = $request->validate([
            'session_id' => ['required', 'integer'], 'label_ids' => ['present', 'array', 'max:50'], 'label_ids.*' => ['string', 'max:40'],
            'new_names' => ['nullable', 'array', 'max:5'], 'new_names.*' => ['string', 'min:1', 'max:100'],
        ]);
        $u = auth()->user();
        $c = $this->contact($contact);
        $s = WahaSession::where('company_id', $u->company_id)->find($d['session_id']);
        abort_unless($s, 422, 'That WhatsApp number no longer exists.');

        try {
            $found = $this->labels->findChat($u->company, $s, $c);
            if ($found === null) { return response()->json(['message' => 'This contact has no chat on that WhatsApp number yet.'], 422); }
            [$chatId, $current] = $found;

            $wanted = array_map('strval', $d['label_ids']);
            if (!empty($d['new_names'])) {
                $existing = $this->labels->labels($u->company, $s);
                foreach ($d['new_names'] as $name) {
                    $same = collect($existing)->first(fn ($l) => mb_strtolower($l['name']) === mb_strtolower($name));   // a label of that name is reused, never doubled
                    if ($same) { $wanted[] = $same['id']; continue; }
                    $id = $this->labels->create($u->company, $s, $name, $existing);
                    $existing[] = ['id' => $id, 'name' => $name, 'color' => null];
                    $wanted[] = $id;
                }
            }
            $wanted = array_values(array_unique($wanted));
            $have = array_column($current, 'id');
            foreach (array_diff($wanted, $have) as $id) { $this->labels->add($u->company, $s, $chatId, (string) $id); }
            foreach (array_diff($have, $wanted) as $id) { $this->labels->remove($u->company, $s, $chatId, (string) $id); }
        } catch (WaChatGatewayException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (\Throwable) {
            return response()->json(['message' => 'Could not reach the WhatsApp gateway.'], 502);
        }

        return response()->json(['message' => 'WhatsApp labels updated.', 'applied' => $wanted, 'labels' => $this->labels->labels($u->company, $s)]);
    }
}
