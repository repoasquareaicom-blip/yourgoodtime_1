<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminWebsiteTrafficController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $today = CarbonImmutable::today(WebsiteTrafficController::TIMEZONE);
        $todayDate = $today->toDateString();
        $filters = $request->validate([
            'period' => ['sometimes', Rule::in(['today', 'yesterday', 'last7', 'last30', 'custom'])],
            'from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'before_or_equal:'.$todayDate],
            'to' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$todayDate],
        ]);

        $yesterday = $today->subDay();
        $last7 = $today->subDays(6);
        $last30 = $today->subDays(29);
        [$from, $to] = match ($filters['period'] ?? 'last7') {
            'today' => [$today, $today],
            'yesterday' => [$yesterday, $yesterday],
            'last7' => [$last7, $today],
            'last30' => [$last30, $today],
            'custom' => [
                CarbonImmutable::parse($filters['from'], WebsiteTrafficController::TIMEZONE),
                CarbonImmutable::parse($filters['to'], WebsiteTrafficController::TIMEZONE),
            ],
        };
        if ($from->diffInDays($to) > 365) {
            throw ValidationException::withMessages(['to' => 'Choose a date range of 366 days or fewer.']);
        }

        if (! Schema::hasTable('website_traffic_stats')) {
            return response()->json([
                'message' => 'Website Analytics needs database setup. Import the website_traffic_stats SQL into the database used by this API.',
                'code' => 'website_traffic_setup_required',
            ], 503)->header('Cache-Control', 'no-store');
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $last30Date = $last30->toDateString();
        $data = DB::transaction(function () use ($last30Date, $todayDate, $fromDate, $toDate): array {
            $base = DB::table('website_traffic_stats');
            $selected = (clone $base)->whereBetween('visit_date', [$fromDate, $toDate]);
            $allReportedDates = (clone $selected)->orWhereBetween('visit_date', [$last30Date, $todayDate]);

            return [
                'days' => $this->totals($allReportedDates, 'visit_date'),
                'hours' => $this->totals(clone $selected, 'visit_hour'),
                'pages' => $this->totals(clone $selected, 'page_name'),
                'devices' => $this->totals($selected, 'device_category'),
            ];
        });

        $days = $data['days'];
        $daily = [];
        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $day = $date->toDateString();
            $daily[] = ['date' => $day, 'page_views' => $days[$day] ?? 0];
        }

        arsort($data['pages']);
        $pageNames = config('website_traffic.pages');
        $pages = [];
        foreach ($data['pages'] as $page => $views) {
            $pages[] = ['page' => $page, 'name' => $pageNames[$page] ?? $page, 'page_views' => $views];
        }

        $sumSince = static fn (CarbonImmutable $date): int => array_sum(array_filter(
            $days, static fn (string $day): bool => $day >= $date->toDateString(), ARRAY_FILTER_USE_KEY,
        ));

        return response()->json(['data' => [
            'timezone' => WebsiteTrafficController::TIMEZONE,
            'today' => $todayDate,
            'from' => $fromDate,
            'to' => $toDate,
            'page_views' => array_sum(array_column($daily, 'page_views')),
            'summary' => [
                'today' => $days[$todayDate] ?? 0,
                'yesterday' => $days[$yesterday->toDateString()] ?? 0,
                'last7' => $sumSince($last7),
                'last30' => $sumSince($last30),
            ],
            'daily' => $daily,
            'hourly' => array_map(fn (int $hour): array => [
                'hour' => $hour, 'page_views' => $data['hours'][$hour] ?? 0,
            ], range(0, 23)),
            'pages' => $pages,
            'devices' => array_map(fn (string $device): array => [
                'device' => $device, 'page_views' => $data['devices'][$device] ?? 0,
            ], ['mobile', 'desktop', 'tablet', 'unknown']),
        ]])->header('Cache-Control', 'no-store');
    }

    private function totals(Builder $query, string $column): array
    {
        return $query->select($column)->selectRaw('SUM(page_views) AS total')
            ->groupBy($column)->pluck('total', $column)->map(fn ($value): int => (int) $value)->all();
    }
}
