<?php

namespace App\Http\Controllers;

use App\Services\AstrologyApiService;
use App\Services\PublicRagaVideos;
use App\Services\RagaValidation;
use App\Services\RagaApiAuditService;
use App\Services\RagaHistoryAnalyticsService;
use App\Services\RagaHistoryQueryService;
use App\Services\RagaHoroscopeService;
use App\Services\RagaLabHistoryService;
use App\Services\RagaRecommendationAuditService;
use App\Services\RagaRecommendationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use DateTimeZone;

class AdminRagaRecommendationController extends Controller
{
    private const CONTEXT_TTL_SECONDS = 3600;

    public function __construct(
        private readonly RagaRecommendationService $service,
        private readonly RagaHoroscopeService $horoscopeService,
        private readonly RagaLabHistoryService $historyService,
        private readonly RagaRecommendationAuditService $audit,
        private readonly RagaApiAuditService $apiAudit,
        private readonly RagaHistoryQueryService $historyQuery,
        private readonly RagaHistoryAnalyticsService $analytics,
        private readonly RagaValidation $validation,
        private readonly PublicRagaVideos $videos,
        private readonly AstrologyApiService $astrologyApi
    ) {
    }

    public function validateRecommendation(int $id): JsonResponse
    {
        return response()->json(['data' => $this->validation->validate($id)])->header('Cache-Control', 'private, no-store');
    }

    public function config(): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->service->config()]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load Raga Recommendation Lab configuration.'], 500);
        }
    }

    public function questions(): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->service->questions()]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load questions.'], 500);
        }
    }

    public function questionContext(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'lagna_code' => ['required', 'string', 'max:30'],
                'question_code' => ['required', 'string', 'max:10'],
            ]);
            return response()->json([
                'success' => true,
                'data' => $this->service->questionContext($validated['lagna_code'], $validated['question_code']),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?: 'Invalid request.', 'errors' => $e->errors()], 422);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to resolve question context.'], 500);
        }
    }

    public function dashaBhukti(Request $request): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_DASHA_BHUKTI, RagaRecommendationAuditService::MODE_MANUAL, function (Request $request): array {
            try {
                $validated = $request->validate([
                    'lagna_code' => ['required', 'string', 'max:30'],
                    'dasha_lord' => ['required', 'string', 'max:20'],
                    'dasha_house' => ['required'],
                    'bhukti_lord' => ['required', 'string', 'max:20'],
                    'bhukti_house' => ['required'],
                ]);
                $context = $request->filled('horoscope_context_token')
                    ? $this->openContext($request, $request->string('horoscope_context_token')->toString()) : null;
                if ($context) {
                    $validated['lagna_code'] = $context['lagna_code'];
                    foreach (['dasha', 'bhukti'] as $period) {
                        $validated[$period.'_house'] = $context['planet_houses'][$validated[$period.'_lord']] ?? null;
                    }
                }
                $result = $this->service->recommendDashaBhukti($validated);
                return [
                    'response' => response()->json(['success' => true, 'data' => $result]),
                    'audit' => [
                        'horoscope_history_id' => $context['horoscope_history_id'] ?? null,
                        'lagna_code' => $validated['lagna_code'],
                        'input' => $validated,
                        'result' => $this->audit->resultSnapshot($result),
                        'matched_rule_id' => $this->audit->matchedRuleId($result),
                        'status' => $this->audit->statusForResult($result),
                        'http_status' => 200,
                        'api_call_count' => 0,
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid request.', 'Unable to find Dasha-Bhukti recommendation.', fn (string $m) => str_contains($m, 'not yet available'));
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to find Dasha-Bhukti recommendation.');
            }
        });
    }

    public function questionRecommendation(Request $request): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_QUESTION, RagaRecommendationAuditService::MODE_MANUAL, function (Request $request): array {
            try {
                $validated = $request->validate([
                    'lagna_code' => ['required', 'string', 'max:30'],
                    'question_code' => ['required', 'string', 'max:10'],
                    'lord_house' => ['required'],
                ]);
                $result = $this->service->recommendQuestionBased($validated);
                return [
                    'response' => response()->json(['success' => true, 'data' => $result]),
                    'audit' => [
                        'lagna_code' => $validated['lagna_code'],
                        'question_code' => $validated['question_code'],
                        'input' => $validated,
                        'result' => $this->audit->resultSnapshot($result),
                        'matched_rule_id' => $this->audit->matchedRuleId($result),
                        'status' => $this->audit->statusForResult($result),
                        'http_status' => 200,
                        'api_call_count' => 0,
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid request.', 'Unable to find question-based recommendation.', fn (string $m) => str_contains($m, 'not yet available'));
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to find question-based recommendation.');
            }
        });
    }

    public function horoscope(Request $request): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_HOROSCOPE_CALCULATION, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request): array {
            try {
                $validated = $this->validateBirthInput($request);
                $actor = $this->audit->resolveActor($request);
                $data = $this->historyService->calculateAndStore($validated, $actor['actor_id'], $actor['access_source']);
                $data['horoscope_context_token'] = $this->sealContext($request, $data, $validated);
                $data['context_ttl_seconds'] = self::CONTEXT_TTL_SECONDS;

                $timelineErrors = $data['timeline']['errors'] ?? [];
                $status = !empty($timelineErrors)
                    ? RagaRecommendationAuditService::STATUS_PARTIAL
                    : RagaRecommendationAuditService::STATUS_SUCCESS;

                return [
                    'response' => response()->json(['success' => true, 'data' => $data]),
                    'audit' => [
                        'lagna_code' => $data['lagna']['code'] ?? null,
                        'horoscope_history_id' => $data['history_id'] ?? null,
                        'input' => $validated,
                        'result' => [
                            'history_id' => $data['history_id'] ?? null,
                            'lagna' => $data['lagna'] ?? null,
                            'current_dasha' => $data['current_dasha'] ?? null,
                            'current_bhukti' => $data['current_bhukti'] ?? null,
                            'dasha_bhukti_recommendation' => $this->audit->resultSnapshot($data['dasha_bhukti_recommendation'] ?? null),
                            'dasha_bhukti_message' => $data['dasha_bhukti_message'] ?? null,
                            'timeline_errors' => $timelineErrors,
                        ],
                        'matched_rule_id' => $this->audit->matchedRuleId($data['dasha_bhukti_recommendation'] ?? null),
                        'status' => $status,
                        'error_code' => !empty($timelineErrors) ? 'TIMELINE_PARTIAL' : null,
                        'error_message' => !empty($timelineErrors) ? implode(' ', $timelineErrors) : null,
                        'http_status' => 200,
                        'api_call_count' => (int) ($data['api_call_count'] ?? 0),
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid birth details.', 'Unable to calculate horoscope.');
            } catch (ConnectionException) {
                return $this->providerErrorOutcome('Astrology service is unavailable or timed out. Please try again.', 'PROVIDER_CONNECTION_ERROR', 504);
            } catch (RuntimeException $e) {
                return $this->providerErrorOutcome('AstrologyAPI error: '.$e->getMessage(), 'PROVIDER_REQUEST_ERROR', 502, $e->getMessage());
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to calculate horoscope.');
            }
        });
    }

    public function horoscopeQuestion(Request $request): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_QUESTION, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request): array {
            try {
                $validated = $request->validate([
                    'horoscope_context_token' => ['required', 'string'],
                    'question_code' => ['required', 'string', 'max:10'],
                ]);
                $context = $this->openContext($request, $validated['horoscope_context_token']);
                $result = $this->horoscopeService->questionRecommendation($context, $validated['question_code']);
                $result['api_call_count'] = 0;
                return [
                    'response' => response()->json(['success' => true, 'data' => $result]),
                    'audit' => [
                        'lagna_code' => $context['lagna_code'] ?? null,
                        'question_code' => $validated['question_code'],
                        'horoscope_history_id' => $context['horoscope_history_id'] ?? null,
                        'input' => ['question_code' => $validated['question_code'], 'lagna_code' => $context['lagna_code'] ?? null, 'lord_house' => $result['question_context']['lord_house'] ?? null],
                        'result' => $this->audit->resultSnapshot($result),
                        'matched_rule_id' => $this->audit->matchedRuleId($result),
                        'status' => $this->audit->statusForResult($result),
                        'http_status' => 200,
                        'api_call_count' => 0,
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid question request.', 'Unable to find question-based recommendation.');
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to find question-based recommendation.');
            }
        });
    }

    public function history(Request $request): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->historyService->list($request->only(['q', 'per_page', 'page']))]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load calculation history.'], 500);
        }
    }

    public function showHistory(Request $request, int $id): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_HISTORY_VIEW, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request) use ($id): array {
            try {
                $data = $this->historyService->show($id);
                $data['horoscope_context_token'] = $this->sealStoredContext($request, $data);
                $data['context_ttl_seconds'] = self::CONTEXT_TTL_SECONDS;
                return [
                    'response' => response()->json(['success' => true, 'data' => $data]),
                    'audit' => [
                        'lagna_code' => $data['lagna']['code'] ?? null,
                        'horoscope_history_id' => $id,
                        'input' => ['history_id' => $id],
                        'status' => RagaRecommendationAuditService::STATUS_SUCCESS,
                        'http_status' => 200,
                        'api_call_count' => 0,
                    ],
                ];
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                return $this->errorOutcome(
                    ValidationException::withMessages(['id' => ['Calculation history record was not found.']]),
                    'Calculation history record was not found.',
                    'Unable to load calculation history record.',
                    null,
                    'RECORD_NOT_FOUND',
                    404,
                    RagaRecommendationAuditService::STATUS_SYSTEM_ERROR
                );
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to load calculation history record.');
            }
        });
    }

    public function loadBhukti(Request $request, int $id): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_LOAD_BHUKTI, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request) use ($id): array {
            try {
                $validated = $request->validate(['maha_lord' => ['required', 'string', 'max:20']]);
                $data = $this->historyService->loadBhukti($id, $validated['maha_lord']);
                $partial = !empty($data['partial_error']);
                return [
                    'response' => response()->json(['success' => true, 'data' => $data]),
                    'audit' => [
                        'horoscope_history_id' => $id,
                        'input' => ['history_id' => $id, 'maha_lord' => $validated['maha_lord']],
                        'result' => [
                            'api_calls_made' => $data['api_calls_made'] ?? 0,
                            'total_api_call_count' => $data['total_api_call_count'] ?? null,
                            'loaded_bhukti_count' => $data['timeline']['loaded_bhukti_count'] ?? null,
                            'remaining_bhukti_count' => $data['timeline']['remaining_bhukti_count'] ?? null,
                        ],
                        'status' => $partial ? RagaRecommendationAuditService::STATUS_PARTIAL : RagaRecommendationAuditService::STATUS_SUCCESS,
                        'error_code' => $partial ? 'BHUKTI_LOAD_FAILED' : null,
                        'error_message' => $partial ? (string) $data['partial_error'] : null,
                        'http_status' => 200,
                        'api_call_count' => (int) ($data['api_calls_made'] ?? 0),
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid request.', 'Unable to load Bhukti details.', null, null, null, null, $id);
            } catch (ConnectionException) {
                return $this->providerErrorOutcome('Astrology service is unavailable or timed out. Please try again.', 'PROVIDER_CONNECTION_ERROR', 504, null, $id);
            } catch (RuntimeException $e) {
                return $this->providerErrorOutcome('AstrologyAPI error: '.$e->getMessage(), 'PROVIDER_REQUEST_ERROR', 502, $e->getMessage(), $id);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                return $this->errorOutcome(
                    ValidationException::withMessages(['id' => ['Calculation history record was not found.']]),
                    'Calculation history record was not found.',
                    'Unable to load Bhukti details.',
                    null,
                    'RECORD_NOT_FOUND',
                    404,
                    RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
                    $id
                );
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to load Bhukti details.', $id);
            }
        });
    }

    public function loadCompleteTimeline(Request $request, int $id): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_LOAD_COMPLETE_TIMELINE, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request) use ($id): array {
            try {
                $data = $this->historyService->loadCompleteTimeline($id);
                $errors = $data['errors'] ?? [];
                return [
                    'response' => response()->json(['success' => true, 'data' => $data]),
                    'audit' => [
                        'horoscope_history_id' => $id,
                        'input' => ['history_id' => $id],
                        'result' => [
                            'api_calls_made' => $data['api_calls_made'] ?? 0,
                            'total_api_call_count' => $data['total_api_call_count'] ?? null,
                            'loaded_bhukti_count' => $data['timeline']['loaded_bhukti_count'] ?? null,
                            'remaining_bhukti_count' => $data['timeline']['remaining_bhukti_count'] ?? null,
                            'is_complete' => $data['timeline']['is_complete'] ?? null,
                        ],
                        'status' => !empty($errors) ? RagaRecommendationAuditService::STATUS_PARTIAL : RagaRecommendationAuditService::STATUS_SUCCESS,
                        'error_code' => !empty($errors) ? 'TIMELINE_PARTIAL' : null,
                        'error_message' => !empty($errors) ? implode(' ', $errors) : null,
                        'http_status' => 200,
                        'api_call_count' => (int) ($data['api_calls_made'] ?? 0),
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid request.', 'Unable to load complete timeline.', null, null, null, null, $id);
            } catch (ConnectionException) {
                return $this->providerErrorOutcome('Astrology service is unavailable or timed out. Please try again.', 'PROVIDER_CONNECTION_ERROR', 504, null, $id);
            } catch (RuntimeException $e) {
                return $this->providerErrorOutcome('AstrologyAPI error: '.$e->getMessage(), 'PROVIDER_REQUEST_ERROR', 502, $e->getMessage(), $id);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                return $this->errorOutcome(
                    ValidationException::withMessages(['id' => ['Calculation history record was not found.']]),
                    'Calculation history record was not found.',
                    'Unable to load complete timeline.',
                    null,
                    'RECORD_NOT_FOUND',
                    404,
                    RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
                    $id
                );
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to load complete timeline.', $id);
            }
        });
    }

    public function recalculateHistory(Request $request, int $id): JsonResponse
    {
        return $this->withAudit($request, RagaRecommendationAuditService::ACTION_RECALCULATE, RagaRecommendationAuditService::MODE_BIRTH, function (Request $request) use ($id): array {
            try {
                $actor = $this->audit->resolveActor($request);
                $data = $this->historyService->recalculate($id, $actor['actor_id'], $actor['access_source']);
                $data['horoscope_context_token'] = $this->sealStoredContext($request, $data);
                $data['context_ttl_seconds'] = self::CONTEXT_TTL_SECONDS;

                $timelineErrors = $data['timeline']['errors'] ?? [];

                return [
                    'response' => response()->json(['success' => true, 'data' => $data]),
                    'audit' => [
                        'lagna_code' => $data['lagna']['code'] ?? null,
                        'horoscope_history_id' => $data['id'] ?? null,
                        'matched_rule_id' => $this->audit->matchedRuleId($data['dasha_bhukti_recommendation'] ?? null),
                        'input' => ['source_history_id' => $id],
                        'result' => [
                            'dasha_bhukti_recommendation' => $this->audit->resultSnapshot($data['dasha_bhukti_recommendation'] ?? null),
                            'new_history_id' => $data['id'] ?? null,
                            'lagna' => $data['lagna'] ?? null,
                            'timeline_errors' => $timelineErrors,
                        ],
                        'status' => !empty($timelineErrors) ? RagaRecommendationAuditService::STATUS_PARTIAL : RagaRecommendationAuditService::STATUS_SUCCESS,
                        'error_code' => !empty($timelineErrors) ? 'TIMELINE_PARTIAL' : null,
                        'error_message' => !empty($timelineErrors) ? implode(' ', $timelineErrors) : null,
                        'http_status' => 200,
                        'api_call_count' => (int) ($data['api_call_count'] ?? 0),
                    ],
                ];
            } catch (ValidationException $e) {
                return $this->errorOutcome($e, 'Invalid request.', 'Unable to recalculate horoscope.', null, null, null, null, $id);
            } catch (ConnectionException) {
                return $this->providerErrorOutcome('Astrology service is unavailable or timed out. Please try again.', 'PROVIDER_CONNECTION_ERROR', 504, null, $id);
            } catch (RuntimeException $e) {
                return $this->providerErrorOutcome('AstrologyAPI error: '.$e->getMessage(), 'PROVIDER_REQUEST_ERROR', 502, $e->getMessage(), $id);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                return $this->errorOutcome(
                    ValidationException::withMessages(['id' => ['Calculation history record was not found.']]),
                    'Calculation history record was not found.',
                    'Unable to recalculate horoscope.',
                    null,
                    'RECORD_NOT_FOUND',
                    404,
                    RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
                    $id
                );
            } catch (Throwable $e) {
                return $this->systemErrorOutcome($e, 'Unable to recalculate horoscope.', $id);
            }
        });
    }

    public function recommendationHistory(Request $request): JsonResponse
    {
        try {
            $filters = $this->sanitizeListFilters($request, [
                'from_date', 'to_date', 'access_source', 'actor_type', 'input_mode',
                'action_type', 'lagna_code', 'status', 'request_id', 'page', 'per_page', 'sort', 'direction',
            ]);
            return response()->json(['success' => true, 'data' => $this->historyQuery->recommendationList($filters)]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load recommendation history.'], 500);
        }
    }

    public function showRecommendationHistory(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->historyQuery->recommendationDetail($id)]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?: 'Record not found.'], 404);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load recommendation history record.'], 500);
        }
    }

    public function apiHistory(Request $request): JsonResponse
    {
        try {
            $filters = $this->sanitizeListFilters($request, [
                'from_date', 'to_date', 'access_source', 'api_name', 'status',
                'request_id', 'horoscope_history_id', 'page', 'per_page', 'sort', 'direction',
            ]);
            return response()->json(['success' => true, 'data' => $this->historyQuery->apiList($filters)]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load API call history.'], 500);
        }
    }

    /**
     * Authorized admin-only endpoint that decrypts stored provider payloads.
     */
    public function apiPayload(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->historyQuery->apiPayload($id)]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?: 'Record not found.'], 404);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load API payload.'], 500);
        }
    }

    public function analyticsSummary(Request $request): JsonResponse
    {
        try {
            $filters = $this->sanitizeListFilters($request, ['from_date', 'to_date', 'access_source']);
            return response()->json(['success' => true, 'data' => $this->analytics->summary($filters)]);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to load analytics summary.'], 500);
        }
    }

    /**
     * Retests a saved recommendation against current rules. No external API calls.
     */
    public function retestRecommendation(Request $request, int $id): JsonResponse
    {
        try {
            $actor = $this->audit->resolveActor($request);
            return response()->json(['success' => true, 'data' => $this->historyQuery->retest($id, $actor)]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?: 'Unable to retest this record.'], 422);
        } catch (Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Unable to retest this recommendation.'], 500);
        }
    }

    /**
     * Runs one logical operation with exactly one audit record (controller layer only),
     * server-derived actor/access source, provider audit context and response timing.
     */
    private function withAudit(Request $request, string $actionType, string $inputMode, callable $operation): JsonResponse
    {
        $startedAt = microtime(true);
        $actor = $this->audit->resolveActor($request);
        $requestId = $this->audit->newRequestId();

        $this->astrologyApi->setRagaAuditContext([
            'request_id' => $requestId,
            'access_source' => $actor['access_source'],
            'attempt_no' => 1,
        ]);

        $auditMeta = [
            'status' => RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
            'http_status' => 500,
            'api_call_count' => 0,
        ];

        try {
            $outcome = $operation($request);
            $response = $outcome['response'];
            $auditMeta = array_merge($auditMeta, $outcome['audit'] ?? []);
            $nested = in_array($actionType, ['HOROSCOPE_CALCULATION', 'RECALCULATE'], true);
            $snapshot = $nested ? ($auditMeta['result']['dasha_bhukti_recommendation'] ?? null) : ($auditMeta['result'] ?? null);
            if (($nested || in_array($actionType, ['QUESTION', 'DASHA_BHUKTI'], true)) && ($snapshot['found'] ?? false)) {
                $origin = $nested ? 'NEW' : (isset($auditMeta['horoscope_history_id']) ? 'CACHE' : 'MANUAL');
                if ($origin === 'CACHE') {
                    $inputMode = RagaRecommendationAuditService::MODE_BIRTH;
                }
                $collections = rescue(fn () => $this->videos->collections($snapshot['recommendations']));
                if ($collections !== null) {
                    $snapshot = $this->validation->capture($snapshot, $collections, $origin);
                    $payload = $response->getData();
                    $target = $nested ? $payload->data->dasha_bhukti_recommendation : $payload->data;
                    $target->retrieval = $snapshot['retrieval'];
                    $response->setData($payload);
                    if ($nested) {
                        $auditMeta['result']['dasha_bhukti_recommendation'] = $snapshot;
                    } else {
                        $auditMeta['result'] = $snapshot;
                    }
                }
            }
            return $response;
        } finally {
            $this->astrologyApi->setRagaAuditContext(null);

            $recommendationHistoryId = $this->audit->log([
                'request_id' => $requestId,
                'access_source' => $actor['access_source'],
                'actor_type' => $actor['actor_type'],
                'actor_id' => $actor['actor_id'],
                'horoscope_history_id' => $auditMeta['horoscope_history_id'] ?? null,
                'input_mode' => $inputMode,
                'action_type' => $actionType,
                'lagna_code' => $auditMeta['lagna_code'] ?? null,
                'question_code' => $auditMeta['question_code'] ?? null,
                'input' => $auditMeta['input'] ?? null,
                'result' => $auditMeta['result'] ?? null,
                'matched_rule_id' => $auditMeta['matched_rule_id'] ?? null,
                'status' => $auditMeta['status'],
                'error_code' => $auditMeta['error_code'] ?? null,
                'error_message' => $auditMeta['error_message'] ?? null,
                'http_status' => $auditMeta['http_status'] ?? null,
                'api_call_count' => (int) ($auditMeta['api_call_count'] ?? 0),
                'response_time_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            if (isset($response, $recommendationHistoryId, $snapshot['retrieval'], $auditMeta['horoscope_history_id'])) {
                $chartId = $auditMeta['horoscope_history_id'];
                $payload->data->retrievals = rescue(fn () => app(\App\Services\RagaRetrievalReport::class)
                    ->byHoroscope([$chartId])[$chartId]);
                $response->setData($payload);
            }

            $this->apiAudit->linkRequest(
                $requestId,
                $recommendationHistoryId,
                isset($auditMeta['horoscope_history_id']) ? (int) $auditMeta['horoscope_history_id'] : null
            );
        }
    }

    private function errorOutcome(
        ValidationException $e,
        string $validationMessage,
        string $fallbackMessage,
        ?callable $unavailableMatcher = null,
        ?string $forcedErrorCode = null,
        ?int $forcedHttpStatus = null,
        ?string $forcedStatus = null,
        ?int $horoscopeHistoryId = null
    ): array {
        $message = (string) (collect($e->errors())->flatten()->first() ?: $validationMessage);
        $mapped = $this->audit->statusForException($e);

        $status = $forcedStatus ?? $mapped['status'];
        $errorCode = $forcedErrorCode ?? $mapped['error_code'];
        $httpStatus = $forcedHttpStatus ?? $mapped['http_status'];

        if ($unavailableMatcher !== null && $unavailableMatcher($message)) {
            $status = RagaRecommendationAuditService::STATUS_UNAVAILABLE;
            $errorCode = 'DATA_UNAVAILABLE';
            $httpStatus = 422;
        }

        return [
            'response' => response()->json([
                'success' => false,
                'message' => $message ?: $fallbackMessage,
                'errors' => $e->errors(),
            ], $httpStatus),
            'audit' => array_filter([
                'horoscope_history_id' => $horoscopeHistoryId,
                'status' => $status,
                'error_code' => $errorCode,
                'error_message' => $message,
                'http_status' => $httpStatus,
                'api_call_count' => 0,
            ], fn ($v) => $v !== null),
        ];
    }

    private function providerErrorOutcome(string $message, string $errorCode, int $httpStatus, ?string $auditMessage = null, ?int $horoscopeHistoryId = null): array
    {
        return [
            'response' => response()->json(['success' => false, 'message' => $message], $httpStatus),
            'audit' => array_filter([
                'horoscope_history_id' => $horoscopeHistoryId,
                'status' => RagaRecommendationAuditService::STATUS_PROVIDER_ERROR,
                'error_code' => $errorCode,
                'error_message' => $auditMessage ?? $message,
                'http_status' => $httpStatus,
                'api_call_count' => 0,
            ], fn ($v) => $v !== null),
        ];
    }

    private function systemErrorOutcome(Throwable $e, string $message, ?int $horoscopeHistoryId = null): array
    {
        report($e);
        $mapped = $this->audit->statusForException($e);

        return [
            'response' => response()->json(['success' => false, 'message' => $message], 500),
            'audit' => array_filter([
                'horoscope_history_id' => $horoscopeHistoryId,
                'status' => RagaRecommendationAuditService::STATUS_SYSTEM_ERROR,
                'error_code' => $mapped['error_code'],
                'error_message' => $message,
                'http_status' => 500,
                'api_call_count' => 0,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * @param array<int,string> $keys
     * @return array<string,mixed>
     */
    private function sanitizeListFilters(Request $request, array $keys): array
    {
        $filters = [];
        foreach ($keys as $key) {
            $value = $request->query($key);
            if ($value !== null && $value !== '') {
                $filters[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        // Whitelist enum-like filters to actual column values.
        $allowed = [
            'access_source' => ['ADMIN_LAB', 'PUBLIC_MUSIC', 'PUBLIC_WEBSITE', 'MOBILE_APP', 'SYSTEM'],
            'actor_type' => ['ADMIN', 'CUSTOMER', 'GUEST'],
            'input_mode' => ['MANUAL', 'BIRTH_DETAILS'],
            'action_type' => ['DASHA_BHUKTI', 'QUESTION', 'HOROSCOPE_CALCULATION', 'LOAD_BHUKTI', 'LOAD_COMPLETE_TIMELINE', 'RECALCULATE', 'HISTORY_VIEW'],
            'status' => ['SUCCESS', 'PARTIAL', 'NO_MATCH', 'UNAVAILABLE', 'VALIDATION_ERROR', 'PROVIDER_ERROR', 'SYSTEM_ERROR', 'FAILED', 'TIMEOUT', 'INVALID_RESPONSE'],
        ];
        foreach ($allowed as $key => $values) {
            if (isset($filters[$key]) && !in_array((string) $filters[$key], $values, true)) {
                unset($filters[$key]);
            }
        }

        foreach (['from_date', 'to_date'] as $key) {
            if (isset($filters[$key]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters[$key])) {
                unset($filters[$key]);
            }
        }

        return $filters;
    }

    private function validateBirthInput(Request $request): array
    {
        return $request->validate([
            'date_of_birth' => ['required', 'date', 'before_or_equal:today'],
            'time_of_birth' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'max:64', function ($attribute, $value, $fail): void {
                try {
                    new DateTimeZone((string) $value);
                } catch (Throwable) {
                    $fail('The birth timezone is invalid.');
                }
            }],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'place_of_birth' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:120'],
            'country_code' => ['nullable', 'string', 'max:10'],
        ]);
    }

    private function sealContext(Request $request, array $data, array $validated): string
    {
        $context = [
            'admin_id' => (string) $request->user()?->getAuthIdentifier(),
            'lagna_code' => $data['lagna']['code'],
            'planet_houses' => $data['planet_houses'],
            'calculated_at' => $data['calculated_at'],
            'horoscope_history_id' => $data['history_id'] ?? null,
            'birth_fingerprint' => hash('sha256', implode('|', [
                $validated['date_of_birth'] ?? '',
                $validated['time_of_birth'] ?? '',
                $validated['timezone'] ?? '',
                (string) ($validated['latitude'] ?? ''),
                (string) ($validated['longitude'] ?? ''),
            ])),
        ];

        return Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR));
    }

    private function sealStoredContext(Request $request, array $data): string
    {
        $birth = is_array($data['birth'] ?? null) ? $data['birth'] : [];
        $context = [
            'admin_id' => (string) $request->user()?->getAuthIdentifier(),
            'lagna_code' => $data['lagna']['code'] ?? '',
            'planet_houses' => $data['planet_houses'] ?? [],
            'calculated_at' => now()->toIso8601String(),
            'horoscope_history_id' => $data['id'] ?? null,
            'birth_fingerprint' => hash('sha256', implode('|', [
                $birth['date_of_birth'] ?? '',
                substr((string) ($birth['time_of_birth'] ?? ''), 0, 5),
                $birth['timezone'] ?? '',
                (string) ($birth['latitude'] ?? ''),
                (string) ($birth['longitude'] ?? ''),
            ])),
        ];
        return Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR));
    }

    private function openContext(Request $request, string $token): array
    {
        try {
            $context = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'horoscope_context_token' => ['The calculated horoscope context is invalid. Please recalculate the horoscope.'],
            ]);
        }

        if (!is_array($context)
            || (string) ($context['admin_id'] ?? '') !== (string) $request->user()?->getAuthIdentifier()
            || !is_string($context['lagna_code'] ?? null)
            || !is_array($context['planet_houses'] ?? null)) {
            throw ValidationException::withMessages([
                'horoscope_context_token' => ['The calculated horoscope context does not belong to this session.'],
            ]);
        }

        try {
            $calculatedAt = CarbonImmutable::parse((string) ($context['calculated_at'] ?? ''));
        } catch (Throwable) {
            $calculatedAt = null;
        }

        if ($calculatedAt === null || $calculatedAt->addSeconds(self::CONTEXT_TTL_SECONDS)->isPast()) {
            throw ValidationException::withMessages([
                'horoscope_context_token' => ['The calculated horoscope context has expired. Please recalculate the horoscope.'],
            ]);
        }

        return $context;
    }
}
