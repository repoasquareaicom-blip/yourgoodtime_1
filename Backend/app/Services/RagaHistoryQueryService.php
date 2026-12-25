<?php

namespace App\Services;

use App\Models\MusicRagaApiHistory;
use App\Models\MusicRagaCalculationHistory;
use App\Models\MusicRagaRecommendationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin-only read/lookup service for Raga Lab audit history:
 * recommendation history lists, investigation detail composition,
 * authorized API payload decryption and retesting of saved recommendations.
 * Never triggers external AstrologyAPI calls.
 */
class RagaHistoryQueryService
{
    private const RECOMMENDATION_SORTS = [
        'created_at' => 'created_at',
        'response_time_ms' => 'response_time_ms',
        'api_call_count' => 'api_call_count',
        'status' => 'status',
        'action_type' => 'action_type',
    ];

    private const API_SORTS = [
        'created_at' => 'created_at',
        'response_time_ms' => 'response_time_ms',
        'api_name' => 'api_name',
        'status' => 'status',
    ];

    public function __construct(
        private readonly RagaRecommendationAuditService $audit,
        private readonly RagaApiAuditService $apiAudit,
        private readonly RagaRecommendationService $recommendationService,
        private readonly RagaLabHistoryService $historyService
    ) {
    }

    /**
     * @param array<string,mixed> $filters
     */
    public function recommendationList(array $filters): array
    {
        $query = MusicRagaRecommendationHistory::query();
        $this->applyRecommendationFilters($query, $filters);
        $this->applySorting($query, $filters, self::RECOMMENDATION_SORTS, 'created_at');

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->paginate($perPage);

        return [
            'items' => collect($paginator->items())->map(fn (MusicRagaRecommendationHistory $row) => $this->recommendationSummary($row))->values()->all(),
            'pagination' => $this->paginationMeta($paginator),
        ];
    }

    /**
     * @param array<string,mixed> $filters
     */
    public function apiList(array $filters): array
    {
        $query = MusicRagaApiHistory::query();
        $this->applyApiFilters($query, $filters);
        $this->applySorting($query, $filters, self::API_SORTS, 'created_at');

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->paginate($perPage);

        return [
            'items' => collect($paginator->items())->map(fn (MusicRagaApiHistory $row) => $this->apiSummary($row))->values()->all(),
            'pagination' => $this->paginationMeta($paginator),
        ];
    }

    /**
     * Investigation detail: recommendation snapshot + linked horoscope data + related API records (metadata only).
     *
     * @throws ValidationException
     */
    public function recommendationDetail(int $id): array
    {
        $row = MusicRagaRecommendationHistory::query()->find($id);

        if ($row === null) {
            throw ValidationException::withMessages(['id' => ['Recommendation history record was not found.']]);
        }

        $detail = $this->recommendationSummary($row) + [
            'input' => $this->decodeJson($row->input_json),
            'result' => $this->decodeJson($row->result_json),
        ];

        $horoscope = null;
        if ($row->horoscope_history_id !== null) {
            try {
                $horoscope = $this->historyService->show((int) $row->horoscope_history_id);
                unset($horoscope['horoscope_context_token']);
            } catch (Throwable) {
                $horoscope = null;
            }
        }
        $detail['horoscope'] = $horoscope;

        $apiRows = $row->request_id !== null
            ? MusicRagaApiHistory::query()->where('request_id', $row->request_id)->orderBy('id')->get()
            : collect();
        $detail['api_calls'] = $apiRows->map(fn (MusicRagaApiHistory $r) => $this->apiSummary($r))->values()->all();
        $detail['can_retest'] = in_array($row->action_type, [
            RagaRecommendationAuditService::ACTION_DASHA_BHUKTI,
            RagaRecommendationAuditService::ACTION_QUESTION,
        ], true);

        return $detail;
    }

    /**
     * Authorized admin-only decryption of one stored provider payload pair.
     */
    public function apiPayload(int $apiHistoryId): array
    {
        $row = MusicRagaApiHistory::query()->find($apiHistoryId);

        if ($row === null) {
            throw ValidationException::withMessages(['id' => ['API history record was not found.']]);
        }

        $requestStatus = $this->apiAudit->payloadStatus($row->request_payload, $row->payload_expires_at);
        $responseStatus = $this->apiAudit->payloadStatus($row->response_payload, $row->payload_expires_at);

        return [
            'id' => $row->id,
            'request_id' => $row->request_id,
            'api_name' => $row->api_name,
            'attempt_no' => (int) $row->attempt_no,
            'payload_expires_at' => $row->payload_expires_at?->toDateTimeString(),
            'request_payload' => $requestStatus['available'] ? $this->apiAudit->decodePayload($row->request_payload) : null,
            'request_payload_status' => $requestStatus,
            'response_payload' => $responseStatus['available'] ? $this->apiAudit->decodePayload($row->response_payload) : null,
            'response_payload_status' => $responseStatus,
        ];
    }

    /**
     * Retests a saved manual recommendation against current database rules.
     * Zero external AstrologyAPI calls. Original record is never modified.
     * Saves the retest as a new history record.
     */
    public function retest(int $id, array $actor): array
    {
        $row = MusicRagaRecommendationHistory::query()->find($id);

        if ($row === null) {
            throw ValidationException::withMessages(['id' => ['Recommendation history record was not found.']]);
        }

        $input = $this->decodeJson($row->input_json);
        $original = $this->decodeJson($row->result_json);

        if (!is_array($input) || $input === []) {
            throw ValidationException::withMessages(['id' => ['Saved input parameters are not available for this record.']]);
        }

        $startedAt = microtime(true);
        $newResult = null;
        $status = RagaRecommendationAuditService::STATUS_SUCCESS;
        $errorCode = null;
        $errorMessage = null;

        try {
            if ($row->action_type === RagaRecommendationAuditService::ACTION_DASHA_BHUKTI) {
                $newResult = $this->recommendationService->recommendDashaBhukti([
                    'lagna_code' => $input['lagna_code'] ?? null,
                    'dasha_lord' => $input['dasha_lord'] ?? null,
                    'dasha_house' => $input['dasha_house'] ?? null,
                    'bhukti_lord' => $input['bhukti_lord'] ?? null,
                    'bhukti_house' => $input['bhukti_house'] ?? null,
                ]);
            } elseif ($row->action_type === RagaRecommendationAuditService::ACTION_QUESTION) {
                $newResult = $this->recommendationService->recommendQuestionBased([
                    'lagna_code' => $input['lagna_code'] ?? null,
                    'question_code' => $input['question_code'] ?? null,
                    'lord_house' => $input['lord_house'] ?? null,
                ]);
            } else {
                throw ValidationException::withMessages(['id' => ['Retesting is only supported for saved Dasha-Bhukti and Question recommendations.']]);
            }

            $status = $this->audit->statusForResult(is_array($newResult) ? $newResult : []);
        } catch (ValidationException $e) {
            $mapped = $this->audit->statusForException($e);
            $status = $mapped['status'];
            $errorCode = $mapped['error_code'];
            $errorMessage = $mapped['error_message'];
        }

        $responseMs = (int) round((microtime(true) - $startedAt) * 1000);

        $retestInput = $input + ['retest_of_recommendation_history_id' => (int) $row->id];

        $newId = $this->audit->log([
            'request_id' => $this->audit->newRequestId(),
            'access_source' => $actor['access_source'] ?? RagaRecommendationAuditService::SOURCE_ADMIN_LAB,
            'actor_type' => $actor['actor_type'] ?? RagaRecommendationAuditService::ACTOR_ADMIN,
            'actor_id' => $actor['actor_id'] ?? null,
            'horoscope_history_id' => $row->horoscope_history_id,
            'input_mode' => $row->input_mode,
            'action_type' => $row->action_type,
            'lagna_code' => $row->lagna_code,
            'question_code' => $row->question_code,
            'input' => $retestInput,
            'result' => $this->audit->resultSnapshot(is_array($newResult) ? $newResult : null),
            'matched_rule_id' => $this->audit->matchedRuleId(is_array($newResult) ? $newResult : null),
            'status' => $status,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'http_status' => $errorCode === null ? 200 : 422,
            'api_call_count' => 0,
            'response_time_ms' => $responseMs,
        ]);

        $differences = $this->compareResults(is_array($original) ? $original : null, is_array($newResult) ? $newResult : null);

        return [
            'original' => [
                'history_id' => (int) $row->id,
                'result' => $original,
                'status' => $row->status,
            ],
            'retest' => [
                'history_id' => $newId,
                'result' => $newResult,
                'status' => $status,
                'error_message' => $errorMessage,
                'response_time_ms' => $responseMs,
                'api_call_count' => 0,
            ],
            'differences' => $differences,
        ];
    }

    private function compareResults(?array $original, ?array $new): array
    {
        $extract = fn (?array $r) => is_array($r)
            ? array_map(
                fn (array $x) => (int) ($x['raga_number'] ?? 0),
                array_values(array_filter((array) ($r['recommendations'] ?? []), 'is_array'))
            )
            : [];

        $originalRagas = $extract($original);
        $newRagas = $extract($new);

        $changed = $originalRagas !== $newRagas
            || (is_array($original) && is_array($new) && (bool) ($original['found'] ?? false) !== (bool) ($new['found'] ?? false));

        return [
            'has_differences' => $changed,
            'original_ragas' => $originalRagas,
            'retest_ragas' => $newRagas,
        ];
    }

    private function recommendationSummary(MusicRagaRecommendationHistory $row): array
    {
        $result = $this->decodeJson($row->result_json);
        $result = $result['dasha_bhukti_recommendation'] ?? $result;
        $ragas = is_array($result)
            ? array_map(
                fn (array $r) => ($r['raga_number'] ?? null),
                array_values(array_filter((array) ($result['recommendations'] ?? []), 'is_array'))
            )
            : [];

        return [
            'id' => (int) $row->id,
            'request_id' => $row->request_id,
            'created_at' => $row->created_at?->setTimezone('Asia/Kolkata')->toDateTimeString(),
            'access_source' => $row->access_source,
            'actor_type' => $row->actor_type,
            'actor_id' => $row->actor_id,
            'actor_label' => $this->actorLabel($row),
            'input_mode' => $row->input_mode,
            'action_type' => $row->action_type,
            'horoscope_history_id' => $row->horoscope_history_id,
            'lagna_code' => $row->lagna_code,
            'question_code' => $row->question_code,
            'retrieval' => $result['retrieval'] ?? null,
            'recommended_ragas' => $ragas,
            'matched_rule_id' => $row->matched_rule_id,
            'status' => $row->status,
            'error_code' => $row->error_code,
            'error_message' => $row->error_message,
            'api_call_count' => (int) $row->api_call_count,
            'response_time_ms' => $row->response_time_ms !== null ? (int) $row->response_time_ms : null,
        ];
    }

    private function actorLabel(MusicRagaRecommendationHistory $row): string
    {
        $id = $row->actor_id !== null ? '#'.$row->actor_id : 'n/a';

        return $row->actor_type.' '.$id;
    }

    private function apiSummary(MusicRagaApiHistory $row): array
    {
        $payloadAvailable = $row->request_payload !== null || $row->response_payload !== null;
        $expired = $row->payload_expires_at !== null && now()->greaterThan($row->payload_expires_at);

        return [
            'id' => (int) $row->id,
            'request_id' => $row->request_id,
            'created_at' => $row->created_at?->setTimezone('Asia/Kolkata')->toDateTimeString(),
            'access_source' => $row->access_source,
            'horoscope_history_id' => $row->horoscope_history_id,
            'recommendation_history_id' => $row->recommendation_history_id,
            'provider' => $row->provider,
            'api_name' => $row->api_name,
            'attempt_no' => (int) $row->attempt_no,
            'http_status' => $row->http_status,
            'status' => $row->status,
            'error_code' => $row->error_code,
            'error_message' => $row->error_message,
            'response_time_ms' => $row->response_time_ms !== null ? (int) $row->response_time_ms : null,
            'response_size_bytes' => $row->response_size_bytes !== null ? (int) $row->response_size_bytes : null,
            'payload_available' => $payloadAvailable && !$expired,
            'payload_expired' => $expired,
        ];
    }

    /**
     * @param array<string,mixed> $filters
     */
    private function applyRecommendationFilters(Builder $query, array $filters): void
    {
        $this->applyCommonFilters($query, $filters);

        foreach (['action_type', 'input_mode', 'actor_type', 'status', 'lagna_code'] as $key) {
            if (!empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }

        if (!empty($filters['request_id'])) {
            $query->where('request_id', 'like', '%'.$filters['request_id'].'%');
        }
    }

    /**
     * @param array<string,mixed> $filters
     */
    private function applyApiFilters(Builder $query, array $filters): void
    {
        $this->applyCommonFilters($query, $filters);

        if (!empty($filters['api_name'])) {
            $query->where('api_name', 'like', '%'.$filters['api_name'].'%');
        }

        foreach (['status'] as $key) {
            if (!empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }

        if (!empty($filters['request_id'])) {
            $query->where('request_id', 'like', '%'.$filters['request_id'].'%');
        }

        if (!empty($filters['horoscope_history_id'])) {
            $query->where('horoscope_history_id', (int) $filters['horoscope_history_id']);
        }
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

    /**
     * @param array<string,mixed> $filters
     * @param array<string,string> $allowed
     */
    private function applySorting(Builder $query, array $filters, array $allowed, string $default): void
    {
        $sortKey = (string) ($filters['sort'] ?? $default);
        $column = $allowed[$sortKey] ?? $allowed[$default];
        $direction = strtolower((string) ($filters['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy($column, $direction);

        if ($column !== 'id') {
            $query->orderBy('id', 'desc');
        }
    }

    private function paginationMeta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    private function decodeJson(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }
}
