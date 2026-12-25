<?php

namespace App\Http\Controllers;

use App\Services\RagaRetrievalReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

class MusicAnalyticsController extends Controller
{
    private const TIMEZONE = 'Asia/Kolkata';
    private const RATE_LIMIT_KEY = 'music-analytics:rasi-views';
    private const RATE_LIMIT_PER_MINUTE = 1200;

    public function record(Request $request): Response
    {
        // Follow the same origin and bot policy as the existing website traffic counter.
        $origins = (array) config('website_traffic.origins', []);
        if (! app()->isProduction()) {
            $origins[] = config('cors.allowed_origins.0');
        }
        $origin = $request->header('Origin');
        if (! in_array($origin, array_filter($origins), true) && ! $this->isLocalDevelopmentRequest($request, $origin)) {
            return response()->noContent(403);
        }
        if (! $request->isJson()) {
            return response()->noContent(415);
        }
        $payload = $request->getContent();
        if (strlen($payload) > 128) {
            return response()->noContent(413);
        }
        $data = json_decode($payload, true);
        if (! is_array($data) || count($data) !== 2
            || ! is_string($data['rasi_code'] ?? null)
            || ! preg_match('/^[a-z]{3,30}$/D', $data['rasi_code'])
            || ! in_array($data['view_type'] ?? null, ['INITIAL', 'SELECTION'], true)) {
            return response()->noContent(422);
        }
        $agent = (string) $request->userAgent();
        if (preg_match('/bot|crawl|spider|slurp|headless|lighthouse|preview|monitor|uptime|curl|wget|whatsapp|facebookexternalhit|facebookcatalog|embedly|pinterest|python-requests|go-http-client/i', $agent)) {
            return response()->noContent();
        }

        try {
            if (RateLimiter::tooManyAttempts(self::RATE_LIMIT_KEY, self::RATE_LIMIT_PER_MINUTE)) {
                return response()->noContent(429, ['Retry-After' => RateLimiter::availableIn(self::RATE_LIMIT_KEY)]);
            }
            RateLimiter::increment(self::RATE_LIMIT_KEY);

            $rasiId = DB::table('music_rasis')
                ->where('rasi_code', $data['rasi_code'])
                ->where('status', 'PUBLISH')
                ->value('id');
            if (! $rasiId) {
                return response()->noContent(404);
            }
            $initial = $data['view_type'] === 'INITIAL' ? 1 : 0;
            $selection = $data['view_type'] === 'SELECTION' ? 1 : 0;
            // Atomic MariaDB increment. Requires UNIQUE (rasi_id, visit_date).
            DB::statement(
                'INSERT INTO music_rasi_view_stats (rasi_id, visit_date, initial_views, selection_views)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    initial_views = initial_views + VALUES(initial_views),
                    selection_views = selection_views + VALUES(selection_views),
                    updated_at = CURRENT_TIMESTAMP',
                [(int) $rasiId, CarbonImmutable::now(self::TIMEZONE)->toDateString(), $initial, $selection]
            );
        } catch (Throwable) {
            Log::error('Music Rasi view counter unavailable.');

            return response()->noContent(503);
        }

        return response()->noContent();
    }

    public function recommendations(Request $request, RagaRetrievalReport $report): JsonResponse
    {
        $today = CarbonImmutable::today(self::TIMEZONE);
        $filters = $request->validate([
            'period' => 'sometimes|in:today,yesterday,last7,last30,all,custom',
            'from' => 'exclude_unless:period,custom|required|date_format:Y-m-d|before_or_equal:'.$today->toDateString(),
            'to' => 'exclude_unless:period,custom|required|date_format:Y-m-d|after_or_equal:from|before_or_equal:'.$today->toDateString(),
        ]);
        [$from, $end] = match ($filters['period'] ?? 'last7') {
            'today' => [$today, $today->addDay()],
            'yesterday' => [$today->subDay(), $today],
            'last7' => [$today->subDays(6), $today->addDay()],
            'last30' => [$today->subDays(29), $today->addDay()],
            'all' => [null, $today->addDay()],
            'custom' => [
                CarbonImmutable::parse($filters['from'], self::TIMEZONE),
                CarbonImmutable::parse($filters['to'], self::TIMEZONE)->addDay(),
            ],
        };
        $data = $report->publicAnalytics($from, $end);
        abort_if($data === null, 503, 'Recommendation history is unavailable.');

        return response()->json(['data' => $data + [
            'today' => $today->toDateString(), 'timezone' => self::TIMEZONE,
            'from' => $from?->toDateString() ?? array_key_first($data['daily']),
            'to' => $end->subDay()->toDateString(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    // Registered only within the existing authenticated admin middleware group.
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'string', 'in:today,last7,week,month,custom'],
            'date_from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
        ]);
        $period = $validated['period'] ?? 'last7';
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $from = match ($period) {
            'today' => $today,
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $today->startOfMonth(),
            'custom' => CarbonImmutable::createFromFormat('!Y-m-d', $validated['date_from'], self::TIMEZONE),
            default => $today->subDays(6),
        };
        $to = $period === 'custom'
            ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date_to'], self::TIMEZONE)
            : $today;

        if ($from->greaterThan($to) || $to->greaterThan($today) || $from->addDays(365)->lessThan($to)) {
            throw ValidationException::withMessages([
                'date_to' => ['Choose an inclusive date range of up to 366 days ending today or earlier.'],
            ]);
        }

        $dates = [$from->toDateString(), $to->toDateString()];
        try {
            $viewTotals = DB::table('music_rasi_view_stats')
                ->whereBetween('visit_date', $dates)
                ->select('rasi_id')
                ->selectRaw('SUM(initial_views) AS initial_views, SUM(selection_views) AS selection_views')
                ->groupBy('rasi_id');

            // Include all Rasis even when no data has been collected yet.
            $rows = DB::table('music_rasis as r')
                ->leftJoinSub($viewTotals, 'v', 'v.rasi_id', '=', 'r.id')
                ->orderBy('r.display_order')
                ->orderBy('r.id')
                ->get([
                    'r.id', 'r.rasi_code', 'r.rasi_name_en', 'r.rasi_name_ta',
                    'r.zodiac_symbol', 'v.initial_views', 'v.selection_views',
                ])
                ->map(function ($row): array {
                    $initial = (int) ($row->initial_views ?? 0);
                    $selection = (int) ($row->selection_views ?? 0);

                    return [
                        'id' => (int) $row->id,
                        'code' => $row->rasi_code,
                        'name_en' => $row->rasi_name_en,
                        'name_ta' => $row->rasi_name_ta,
                        'zodiac_symbol' => $row->zodiac_symbol,
                        'initial_views' => $initial,
                        'selection_views' => $selection,
                        'total_views' => $initial + $selection,
                    ];
                });
            $initial = (int) $rows->sum('initial_views');
            $selection = (int) $rows->sum('selection_views');
            $total = $initial + $selection;
            $pageViews = (int) DB::table('website_traffic_stats')
                ->where('page_name', 'music')
                ->whereBetween('visit_date', $dates)
                ->sum('page_views');

            return response()->json([
                'success' => true,
                'data' => [
                    'period' => $period,
                    'date_from' => $dates[0],
                    'date_to' => $dates[1],
                    'timezone' => self::TIMEZONE,
                    'music_page_views' => $pageViews,
                    'initial_views' => $initial,
                    'selection_views' => $selection,
                    'total_views' => $total,
                    'rasis' => $rows->map(function (array $row) use ($total): array {
                        $row['percentage'] = $total > 0 ? round($row['total_views'] * 100 / $total, 1) : 0;
                        return $row;
                    })->values(),
                ],
            ])->header('Cache-Control', 'no-store');
        } catch (Throwable) {
            Log::error('Music analytics report unavailable.');

            return response()->json(['success' => false, 'message' => 'Unable to load music analytics.'], 503);
        }
    }

    private function isLocalDevelopmentRequest(Request $request, ?string $origin): bool
    {
        if (PHP_SAPI !== 'cli-server'
            || ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || ! in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return false;
        }

        if ($origin === null || $origin === 'null') {
            return $request->header('Sec-Fetch-Site') === 'same-origin';
        }

        return (bool) preg_match('#^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$#D', $origin);
    }
}
