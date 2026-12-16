<?php

namespace App\Modules\Analytics\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\User;
use App\Modules\Analytics\Services\AnalyticsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Portal: GET analytics/leads-home (the dashboard's lead trend card). The route has no permission middleware and no per-user scoping,
 * so the numbers are company-wide; the tool asks for dashboard / analytics access and the leads module on top.
 */
#[IsReadOnly]
#[IsDestructive(false)]
class GetDashboardSummary extends TeamzoTool
{
    private const MAX_DAYS = 92;

    protected string $name = 'get_dashboard_summary';

    protected string $description = 'The dashboard lead numbers for a date range (default the last 7 days): leads received, converted, closed, rejected, pending and follow-ups, in total and day by day.';

    protected ?string $module = 'leads';

    protected array $permissions = ['dashboard.view', 'analytics.view_all', 'analytics.view_own'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('First day, YYYY-MM-DD. Default: 7 days ago.'),
            'to'   => $schema->string()->description('Last day, YYYY-MM-DD. Default: today. At most 92 days after from.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->subDays(7)->startOfDay();
        $to   = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();

        if ($to->lt($from)) {
            return Response::error('"to" must not be before "from".');
        }
        // Whole days between the two calendar dates ($to is end-of-day, so a float diff would make from + 92 read as 92.99 and fail).
        if ((int) $from->diffInDays($to->copy()->startOfDay()) > self::MAX_DAYS) {
            return Response::error('Choose a range of at most ' . self::MAX_DAYS . ' days.');
        }

        $r = app(AnalyticsService::class)->leadsSeries((int) $user->company_id, $from, $to);

        return [
            'from'   => $from->toDateString(),
            'to'     => $to->toDateString(),
            'totals' => $r['totals'],
            'series' => $r['series'],
            'url'    => $this->portalUrl('/dashboard'),
        ];
    }

    protected function summarize(array $result): ?string
    {
        return isset($result['from']) ? "dashboard {$result['from']} to {$result['to']}" : null;
    }
}
