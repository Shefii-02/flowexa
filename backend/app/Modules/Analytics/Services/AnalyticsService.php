<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Analytics\Repositories\Interfaces\AnalyticsRepositoryInterface;

class AnalyticsService
{
    public function __construct(
        private readonly AnalyticsRepositoryInterface $analyticsRepository,
    ) {}

    public function overview(int $companyId): array  { return $this->analyticsRepository->overview($companyId); }
    public function campaigns(int $companyId): array  { return $this->analyticsRepository->campaigns($companyId); }
    public function flows(int $companyId): array      { return $this->analyticsRepository->flows($companyId); }
    public function staff(int $companyId): array      { return $this->analyticsRepository->staff($companyId); }
    public function wallet(int $companyId): array     { return $this->analyticsRepository->wallet($companyId); }
    public function leads(int $companyId): array      { return $this->analyticsRepository->leads($companyId); }
    public function messages(int $companyId): array   { return $this->analyticsRepository->messages($companyId); }

    /**
     * Daily (or, with $hourly, hourly) series of leads created / converted / closed / rejected / pending / follow-ups between two moments,
     * plus the totals. Shared by GET analytics/leads-home and the MCP get_dashboard_summary tool.
     *
     * @return array{series: array<int, array<string, mixed>>, totals: array<string, int>}
     */
    public function leadsSeries(int $companyId, \Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to, bool $hourly = false): array
    {
        $keys = ['leads', 'converted', 'closed', 'rejected', 'pending', 'followups'];
        $days = [];
        for ($d = $from->copy()->startOfDay(); $d <= $to; $hourly ? $d->addHour() : $d->addDay()) { $days[$hourly ? $d->format('Y-m-d H') : $d->toDateString()] = array_fill_keys($keys, 0); }
        $base = fn () => \DB::table('leads')->where('company_id', $companyId)->whereNull('deleted_at');
        $fill = function ($q, string $col, string $key) use (&$days, $from, $to, $hourly) {
            $expr = $hourly ? "DATE_FORMAT($col,'%Y-%m-%d %H')" : "DATE($col)";
            foreach ($q->whereBetween($col, [$from, $to])->select(\DB::raw("$expr as d"), \DB::raw('count(*) as c'))->groupBy('d')->get() as $r) {
                if (isset($days[$r->d])) { $days[$r->d][$key] += (int) $r->c; }
            }
        };
        $fill($base(), 'created_at', 'leads');
        $fill($base()->where('stage', 'enrolled'), 'enrolled_at', 'converted');
        $fill($base()->where('stage', 'enrolled'), 'enrolled_at', 'closed');
        $fill($base()->where('stage', 'lost'), 'lost_at', 'closed');
        $fill($base()->where('stage', 'lost'), 'lost_at', 'rejected');
        $fill($base()->whereIn('stage', ['new', 'contacted']), 'created_at', 'pending');
        $fill($base()->where('stage', 'follow_up'), 'created_at', 'followups');

        $series = [];
        foreach ($days as $date => $v) { $series[] = ['date' => $date] + $v; }
        $totals = [];
        foreach ($keys as $k) { $totals[$k] = array_sum(array_column($series, $k)); }
        return ['series' => $series, 'totals' => $totals];
    }
}
