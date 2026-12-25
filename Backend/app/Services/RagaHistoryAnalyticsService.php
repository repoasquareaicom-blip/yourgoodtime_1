<?php

namespace App\Services;

use App\Models\MusicRagaApiHistory;
use App\Models\MusicRagaRecommendationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reusable analytics queries for Raga Lab history.
 * Intentionally separate from (and does not modify) existing website traffic analytics.
 */
class RagaHistoryAnalyticsService
{
    private const RECOMMENDATION_ACTIONS = [
        RagaRecommendationAuditService::ACTION_DASHA_BHUKTI,
        RagaRecommendationAuditService::ACTION_QUESTION,
    ];

    private const SUCCESS_STATUSES = [RagaRecommendationAuditService::STATUS_SUCCESS];

    private const NO_MATCH_STATUSES = [
        RagaRecommendationAuditService::STATUS_NO_MATCH,
        RagaRecommendationAuditService::STATUS_UNAVAILABLE,
    ];

    private const ERROR_STATUSES = [
        RagaRecommendationAuditService::STATUS_VALIDATION_ERROR,
        RagaRecommendationAuditService::STATUS_PROVIDER_ERROR,
        RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
    ];

    /**
     * @param array<string,mixed> $filters
     */
    public function summary(array $filters): array
    {
        $recommendations = $this->filteredRecommendationQuery($filters)
            ->whereIn('action_type', self::RECOMMENDATION_ACTIONS);

        $attempts = (clone $recommendations)->count();
        $successful = (clone $recommendations)->whereIn('status', self::SUCCESS_STATUSES)->count();
        $noMatch = (clone $recommendations)->whereIn('status', self::NO_MATCH_STATUSES)->count();
        $errors = (clone $recommendations)->whereIn('status', self::ERROR_STATUSES)->count();
        $partial = (clone $recommendations)->where('status', RagaRecommendationAuditService::STATUS_PARTIAL)->count();
        $avgResponseMs = (clone $recommendations)->whereNotNull('response_time_ms')->avg('response_time_ms');

        $apiQuery = $this->filteredApiQuery($filters);
        $apiCalls = (clone $apiQuery)->count();
        $apiFailed = (clone $apiQuery)->where('status', '!=', 'SUCCESS')->count();
        $apiAvgMs = (clone $apiQuery)->whereNotNull('response_time_ms')->avg('response_time_ms');

        return [
            'recommendation_attempts' => $attempts,
            'successful_recommendations' => $successful,
            'no_match_or_unavailable' => $noMatch,
            'partial' => $partial,
            'errors' => $errors,
            'average_response_time_ms' => $avgResponseMs !== null ? (int) round((float) $avgResponseMs) : null,
            'total_api_calls' => $apiCalls,
            'failed_api_calls' => $apiFailed,
            'average_api_response_time_ms' => $apiAvgMs !== null ? (int) round((float) $apiAvgMs) : null,
            'by_access_source' => $this->byAccessSource($filters),
        ];
    }

    /**
     * @param array<string,mixed> $filters
     */
    private function byAccessSource(array $filters): array
    {
        $rows = $this->filteredRecommendationQuery($filters)
            ->whereIn('action_type', self::RECOMMENDATION_ACTIONS)
            ->select('access_source', DB::raw('COUNT(*) as attempts'), DB::raw("SUM(CASE WHEN status = 'SUCCESS' THEN 1 ELSE 0 END) as successful"))
            ->groupBy('access_source')
            ->get();

        return $rows->map(fn ($r) => [
            'access_source' => $r->access_source,
            'attempts' => (int) $r->attempts,
            'successful' => (int) $r->successful,
        ])->values()->all();
    }

    /**
     * @param array<string,mixed> $filters
     */
    public function filteredRecommendationQuery(array $filters): Builder
    {
        $query = MusicRagaRecommendationHistory::query();
        $this->applyCommonFilters($query, $filters);

        foreach (['action_type', 'input_mode', 'actor_type', 'status'] as $key) {
            if (!empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }

        if (!empty($filters['lagna_code'])) {
            $query->where('lagna_code', $filters['lagna_code']);
        }

        if (!empty($filters['request_id'])) {
            $query->where('request_id', $filters['request_id']);
        }

        return $query;
    }

    /**
     * @param array<string,mixed> $filters
     */
    public function filteredApiQuery(array $filters): Builder
    {
        $query = MusicRagaApiHistory::query();
        $this->applyCommonFilters($query, $filters);

        if (!empty($filters['api_name'])) {
            $query->where('api_name', 'like', $filters['api_name'].'%');
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['request_id'])) {
            $query->where('request_id', $filters['request_id']);
        }

        return $query;
    }

    /**
     * @param array<string,mixed> $filters
     */
    private function applyCommonFilters(Builder $query, array $filters): void
    {
        if (!empty($filters['from_date'])) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from_date'], 'Asia/Kolkata')->startOfDay()->setTimezone(config('app.timezone')));
        }

        if (!empty($filters['to_date'])) {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['to_date'], 'Asia/Kolkata')->startOfDay()->addDay()->setTimezone(config('app.timezone')));
        }

        if (!empty($filters['access_source'])) {
            $query->where('access_source', $filters['access_source']);
        }
    }
}
