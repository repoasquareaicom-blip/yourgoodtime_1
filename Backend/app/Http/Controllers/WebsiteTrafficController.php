<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class WebsiteTrafficController extends Controller
{
    public const TIMEZONE = 'Asia/Kolkata';
    public const ADMIN_SIGN_IN = 'admin_sign_in';

    private const RATE_LIMIT_KEY = 'website-traffic:page-views';
    private const RATE_LIMIT_PER_MINUTE = 1200;

    public function store(Request $request): Response
    {
        $origins = config('website_traffic.origins');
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
        if (! is_array($data) || count($data) !== 1 || ! is_string($data['page'] ?? null)) {
            return response()->noContent(422);
        }

        if ($data['page'] === self::ADMIN_SIGN_IN) {
            return response()->noContent();
        }

        if (! array_key_exists($data['page'], config('website_traffic.pages'))) {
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

            $now = CarbonImmutable::now(self::TIMEZONE);
            DB::table('website_traffic_stats')->upsert([
                'visit_date' => $now->toDateString(),
                'visit_hour' => $now->hour,
                'visit_minute' => $now->minute,
                'page_name' => $data['page'],
                'device_category' => $this->deviceCategory($agent),
                'page_views' => 1,
            ], ['visit_date', 'visit_hour', 'visit_minute', 'page_name', 'device_category'], ['page_views' => DB::raw('page_views + 1')]);
        } catch (Throwable) {
            Log::error('Website traffic counter unavailable.');

            return response()->noContent(503);
        }

        return response()->noContent();
    }

    private function isLocalDevelopmentRequest(Request $request, ?string $origin): bool
    {
        if (PHP_SAPI !== 'cli-server'
            || ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || ! in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return false;
        }

        if ($origin === null || $origin === 'null') {
            // The same-origin Vite proxy can receive this header with referrers disabled.
            return $request->header('Sec-Fetch-Site') === 'same-origin';
        }

        return (bool) preg_match('#^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$#D', $origin);
    }

    private function deviceCategory(string $agent): string
    {
        return match (true) {
            (bool) preg_match('/ipad|tablet|kindle|silk\/|playbook|android(?!.*mobile)/i', $agent) => 'tablet',
            (bool) preg_match('/mobile|iphone|ipod|android|opera mini|iemobile/i', $agent) => 'mobile',
            (bool) preg_match('/windows nt|macintosh|x11|cros/i', $agent) => 'desktop',
            default => 'unknown',
        };
    }
}
