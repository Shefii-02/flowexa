<?php

namespace App\Modules\Calendar\Mcp\Tools;

use App\Mcp\Concerns\TranslatesModuleErrors;
use App\Models\Company;
use App\Models\User;
use App\Modules\Calendar\Services\CalendarService;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use App\Http\Middleware\PlanFeatureMiddleware;
use App\Models\CalendarEvent;

/**
 * Portal: POST tasks/calendar-events (module tasks, plan feature calendar). Without calendar.manage_all you can only book for yourself.
 * A booking has a single assignee, so every attendee gets their own booking of the same time.
 */
#[IsDestructive(false)]
class CreateEvent extends CalendarTool
{
    use TranslatesModuleErrors;

    protected string $name = 'create_event';

    protected string $description = 'Book a calendar event. Without attendee_ids it is booked for you; with them, each colleague gets a booking of the same time (needs permission to book for others). Refuses a time clash.';

    protected string $scope = 'teamzo.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'title'        => $schema->string()->description('Event title (up to 200 characters).')->required(),
            'start'        => $schema->string()->description('Start time, ISO 8601, e.g. 2026-12-18T15:00:00+05:30.')->required(),
            'end'          => $schema->string()->description('End time, ISO 8601. Defaults to 30 minutes after the start.'),
            'attendee_ids' => $schema->array()->items($schema->integer())->description('User ids of colleagues of the same company to book for.'),
            'lead_id'      => $schema->integer()->description('A lead you can see to link the event to.'),
            'description'  => $schema->string()->description('Notes (up to 2000 characters).'),
            'location'     => $schema->string()->description('Where it takes place.'),
            'type'         => $schema->string()->description('appointment (default), followup, callback or meeting.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $cid = (int) $user->company_id;
        $data = $request->validate([
            'title'          => ['required', 'string', 'max:200'],
            'start'          => ['required', 'date'],
            'end'            => ['nullable', 'date', 'after:start'],
            'attendee_ids'   => ['nullable', 'array', 'max:20'],
            'attendee_ids.*' => ['integer', Rule::exists('users', 'id')->where('company_id', $cid)],
            'lead_id'        => ['nullable', 'integer'],
            'description'    => ['nullable', 'string', 'max:2000'],
            'location'       => ['nullable', 'string', 'max:200'],
            'type'           => ['nullable', Rule::in(CalendarEvent::TYPES)],
        ]);

        if ($deny = PlanFeatureMiddleware::denial($user, 'calendar')) {
            return Response::error($deny['message']);
        }

        $attendees = array_values(array_unique(array_map('intval', $data['attendee_ids'] ?? []))) ?: [(int) $user->id];
        if (!$this->canManageAll($user) && $attendees !== [(int) $user->id]) {
            return Response::error('You can only book for yourself.');
        }

        $starts = Carbon::parse($data['start']);
        $ends   = !empty($data['end']) ? Carbon::parse($data['end']) : $starts->copy()->addMinutes(30);

        return $this->translating(function () use ($data, $user, $cid, $attendees, $starts, $ends) {
            $contactId = null;
            if (!empty($data['lead_id'])) {
                // the same visibility as the lead list: a lead of another company or another person's is "not found"
                $lead = app(LeadService::class)->show((int) $data['lead_id'], $cid, (int) $user->id, $user->hasPermission('leads.view_all'));
                $contactId = $lead->contact_id;
            }

            $calendar = app(CalendarService::class);
            $company = Company::findOrFail($cid);

            // Clash check and every booking in one transaction: a failure part-way through the attendees leaves no partial bookings.
            return DB::transaction(function () use ($calendar, $company, $data, $user, $attendees, $starts, $ends, $contactId) {
                foreach ($attendees as $staffId) {
                    if ($calendar->hasConflict($company, $starts, $ends, $staffId)) {
                        return Response::error('This staff member already has something booked in that window.');
                    }
                }

                $events = [];
                foreach ($attendees as $staffId) {
                    $events[] = $this->shape($calendar->book($company, [
                        'title'       => $data['title'],
                        'description' => $data['description'] ?? null,
                        'location'    => $data['location'] ?? null,
                        'type'        => $data['type'] ?? 'appointment',
                        'starts_at'   => $starts->toIso8601String(),
                        'ends_at'     => $ends->toIso8601String(),
                        'lead_id'     => $data['lead_id'] ?? null,
                        'contact_id'  => $contactId,
                        'assigned_to' => $staffId,
                        'created_by'  => $user->id,
                    ])->load('assignee:id,name'));
                }

                return ['events' => $events];
            });
        });
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['events']) ? count($result['events']) . ' event(s) booked' : null;
    }
}
