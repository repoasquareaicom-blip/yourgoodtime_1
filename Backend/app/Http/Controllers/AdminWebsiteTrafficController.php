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
        $now = CarbonImmutable::now(WebsiteTrafficController::TIMEZONE);
        $today = $now->startOfDay();
        $todayDate = $today->toDateString();
        $filters = $request->validate([
            'period' => ['sometimes', Rule::in(['last_hour', 'today', 'yesterday', 'week', 'month', 'last7', 'last30', 'custom'])],
            'from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'before_or_equal:'.$todayDate],
            'to' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$todayDate],
        ]);

        $yesterday = $today->subDay();
        $last7 = $today->subDays(6);
        $last30 = $today->subDays(29);
        $period = $filters['period'] ?? 'last7';
        $endMinute = $now->startOfMinute()->addMinute();
        $lastHour = $period === 'last_hour';
        [$from, $to] = match ($period) {
            'last_hour' => [$endMinute->subHour(), $today],
            'today' => [$today, $today],
            'yesterday' => [$yesterday, $yesterday],
            'week' => [$today->startOfWeek(CarbonImmutable::MONDAY), $today],
            'month' => [$today->startOfMonth(), $today],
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

        if (! Schema::hasColumn('website_traffic_stats', 'visit_minute')) {
            return response()->json([
                'message' => 'Website Analytics needs database setup. Apply the website traffic migrations to the database used by this API.',
                'code' => 'website_traffic_setup_required',
            ], 503)->header('Cache-Control', 'no-store');
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $last30Date = $last30->toDateString();
        $end = $lastHour ? $endMinute : $to->addDay();
        $data = DB::transaction(function () use ($last30Date, $todayDate, $fromDate, $toDate, $from, $end, $lastHour, $period): array {
            $base = DB::table('website_traffic_stats')->where('page_name', '!=', WebsiteTrafficController::ADMIN_SIGN_IN);
            $selected = (clone $base)->whereBetween('visit_date', [$fromDate, $toDate]);
            $allReportedDates = (clone $base)->where(fn (Builder $query) => $query
                ->whereBetween('visit_date', [$fromDate, $toDate])
                ->orWhereBetween('visit_date', [$last30Date, $todayDate]));

            if ($lastHour) {
                $selected->where(fn (Builder $query) => $this->withinMinutes($query, $from, $end));
            }

            return [
                'days' => $this->totals($allReportedDates, 'visit_date'),
                'selected_days' => $lastHour ? $this->totals(clone $selected, 'visit_date') : null,
                'hours' => $this->totals(clone $selected, 'visit_hour'),
                'pages' => $this->pages(clone $selected, $period === 'today' ? $from : null),
                'devices' => $this->totals(clone $selected, 'device_category'),
                'minutes' => $lastHour ? $selected->select('visit_date', 'visit_hour', 'visit_minute')
                    ->selectRaw('SUM(page_views) AS total')->groupBy('visit_date', 'visit_hour', 'visit_minute')->get() : [],
                'registrations' => $this->registrations($from, $end, $lastHour),
            ];
        });

        $days = $data['days'];
        $selectedDays = $data['selected_days'] ?? $days;
        $registrations = $data['registrations'];
        $daily = [];
        for ($date = $from->startOfDay(); $date->lte($to); $date = $date->addDay()) {
            $day = $date->toDateString();
            $daily[] = ['date' => $day, 'page_views' => $selectedDays[$day] ?? 0, 'registrations' => $registrations['days'][$day] ?? 0];
        }

        $hourly = array_map(fn (int $hour): array => [
            'hour' => $hour,
            'page_views' => $data['hours'][$hour] ?? 0,
            'registrations' => $registrations['hours'][$hour] ?? 0,
        ], range(0, 23));

        $timeline = match ($period) {
            'last_hour' => $this->lastHourTimeline($from, $data['minutes'], $registrations['minutes']),
            'today' => array_map(fn (array $row): array => [
                ...$row, 'timestamp' => $today->setHour($row['hour'])->toIso8601String(),
            ], array_slice($hourly, 0, $now->hour + 1)),
            default => [],
        };

        $sumSince = static fn (CarbonImmutable $date): int => array_sum(array_filter(
            $days, static fn (string $day): bool => $day >= $date->toDateString(), ARRAY_FILTER_USE_KEY,
        ));

        return response()->json(['data' => [
            'timezone' => WebsiteTrafficController::TIMEZONE,
            'today' => $todayDate,
            'from' => $fromDate,
            'to' => $toDate,
            'music_recommendations' => $request->boolean('include_music', true) ? rescue(fn () => app(\App\Services\RagaRetrievalReport::class)->publicTotals($from, $end)) : null,
            'page_views' => array_sum(array_column($daily, 'page_views')),
            'registrations' => array_sum(array_column($daily, 'registrations')),
            'summary' => [
                'today' => $days[$todayDate] ?? 0,
                'yesterday' => $days[$yesterday->toDateString()] ?? 0,
                'last7' => $sumSince($last7),
                'last30' => $sumSince($last30),
            ],
            'daily' => $daily,
            'hourly' => $hourly,
            'timeline' => $timeline,
            'pages' => $data['pages'],
            'devices' => array_map(fn (string $device): array => [
                'device' => $device, 'page_views' => $data['devices'][$device] ?? 0,
            ], ['mobile', 'desktop', 'tablet', 'unknown']),
        ]])->header('Cache-Control', 'no-store');
    }

    private function pages(Builder $query, ?CarbonImmutable $today): array
    {
        $query->select('page_name')->selectRaw('SUM(page_views) AS total')
            ->groupBy('page_name')->orderByDesc('total')->orderBy('page_name');

        if ($today !== null) {
            // Legacy rows use minute 60. Their hour is known, but they have no minute timestamp.
            $query->selectRaw('MAX(visit_hour) AS latest_hour')
                ->selectRaw('MAX(CASE WHEN visit_minute < 60 THEN visit_hour * 100 + visit_minute END) AS latest_minute');
        }

        $names = config('website_traffic.pages');

        return $query->get()->map(function ($row) use ($names, $today): array {
            $page = ['page' => $row->page_name, 'name' => $names[$row->page_name] ?? $row->page_name, 'page_views' => (int) $row->total];
            if ($today !== null) {
                $hour = (int) $row->latest_hour;
                $minute = $row->latest_minute === null ? null : (int) $row->latest_minute;
                $hasMinute = $minute !== null && intdiv($minute, 100) === $hour;
                $page['last_view_at'] = $today->setTime($hour, $hasMinute ? $minute % 100 : 0)->toIso8601String();
                $page['last_view_precision'] = $hasMinute ? 'minute' : 'hour';
            }

            return $page;
        })->all();
    }

    private function withinMinutes(Builder $query, CarbonImmutable $from, CarbonImmutable $end): void
    {
        for ($hour = $from->startOfHour(); $hour->lt($end); $hour = $hour->addHour()) {
            $firstMinute = $hour->isSameHour($from) ? $from->minute : 0;
            $lastMinute = $hour->isSameHour($end) ? $end->minute - 1 : 59;
            $query->orWhere(fn (Builder $bucket) => $bucket->where('visit_date', $hour->toDateString())
                ->where('visit_hour', $hour->hour)->whereBetween('visit_minute', [$firstMinute, $lastMinute]));
        }
    }

    private function registrations(CarbonImmutable $from, CarbonImmutable $end, bool $byMinute): array
    {
        $storageTimezone = config('app.timezone');
        $timezone = WebsiteTrafficController::TIMEZONE;
        $sameTimezone = $storageTimezone === $timezone;
        $length = $byMinute ? 16 : 13;
        $bucket = $sameTimezone ? "SUBSTR(created_at, 1, {$length})" : 'created_at';
        $totals = ['days' => [], 'hours' => [], 'minutes' => []];
        $rows = DB::table('users')
            ->where('created_at', '>=', $from->setTimezone($storageTimezone))
            ->where('created_at', '<', $end->setTimezone($storageTimezone))
            ->selectRaw("{$bucket} AS bucket, COUNT(*) AS total")->groupByRaw($bucket)->cursor();

        foreach ($rows as $row) {
            $timestamp = $sameTimezone ? $row->bucket.($byMinute ? ':00' : ':00:00') : $row->bucket;
            $time = CarbonImmutable::parse($timestamp, $storageTimezone)->setTimezone($timezone);
            $keys = ['days' => $time->toDateString(), 'hours' => $time->hour];
            if ($byMinute) {
                $keys['minutes'] = $time->format('Y-m-d H:i');
            }
            foreach ($keys as $unit => $key) {
                $totals[$unit][$key] = ($totals[$unit][$key] ?? 0) + (int) $row->total;
            }
        }

        return $totals;
    }

    private function lastHourTimeline(CarbonImmutable $from, iterable $minuteRows, array $registrations): array
    {
        $views = [];
        foreach ($minuteRows as $row) {
            $key = sprintf('%s %02d:%02d', $row->visit_date, $row->visit_hour, $row->visit_minute);
            $views[$key] = (int) $row->total;
        }

        $timeline = [];
        for ($offset = 0; $offset < 60; $offset += 5) {
            $point = $from->addMinutes($offset);
            $row = ['timestamp' => $point->toIso8601String(), 'page_views' => 0, 'registrations' => 0];
            for ($minute = 0; $minute < 5; $minute++) {
                $key = $point->addMinutes($minute)->format('Y-m-d H:i');
                $row['page_views'] += $views[$key] ?? 0;
                $row['registrations'] += $registrations[$key] ?? 0;
            }
            $timeline[] = $row;
        }

        return $timeline;
    }

    private function totals(Builder $query, string $column): array
    {
        return $query->select($column)->selectRaw('SUM(page_views) AS total')
            ->groupBy($column)->pluck('total', $column)->map(fn ($value): int => (int) $value)->all();
    }
}
