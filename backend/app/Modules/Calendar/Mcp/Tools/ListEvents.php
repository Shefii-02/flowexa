<?php

namespace App\Modules\Calendar\Mcp\Tools;

use App\Models\Company;
use App\Models\User;
use App\Modules\Calendar\Services\CalendarService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Portal: GET tasks/calendar-events (module tasks). Without calendar.view_all only the caller's own bookings. */
#[IsReadOnly]
#[IsDestructive(false)]
class ListEvents extends CalendarTool
{
    protected string $name = 'list_events';

    protected string $description = 'List calendar bookings (appointments, follow-ups, callbacks, meetings) in a date range. Without access to everyone\'s calendar you only see your own. Defaults to the last 7 days and the next 30.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'from'     => $schema->string()->description('Start of the range (ISO 8601 date or time).'),
            'to'       => $schema->string()->description('End of the range (ISO 8601 date or time).'),
            'staff_id' => $schema->integer()->description('Only this staff member\'s bookings (needs access to everyone\'s calendar).'),
            'mine'     => $schema->boolean()->description('Only your own bookings.'),
            'lead_id'  => $schema->integer()->description('Only bookings made for this lead.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'staff_id' => ['nullable', 'integer'],
            'mine'     => ['nullable', 'boolean'],
            'lead_id'  => ['nullable', 'integer'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $from = !empty($data['from']) ? Carbon::parse($data['from']) : now()->subDays(7);
        $to   = !empty($data['to']) ? Carbon::parse($data['to']) : now()->addDays(30);
        $all = $this->canViewAll($user);
        $onlyMine = !$all || !empty($data['mine']);

        $events = app(CalendarService::class)->upcoming(
            Company::findOrFail((int) $user->company_id), $from, $to,
            $onlyMine ? (int) $user->id : null,
            $all && !$onlyMine ? ($data['staff_id'] ?? null) : null,
            $data['lead_id'] ?? null,
        );

        $p = new LengthAwarePaginator($events->forPage($page, $per)->values(), $events->count(), $per, $page);

        return $this->paginated($p, fn ($e) => $this->shape($e));
    }
}
