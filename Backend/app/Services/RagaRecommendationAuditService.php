<?php

namespace App\Services;

use App\Models\MusicRagaRecommendationHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Centralized audit logging for Raga Lab recommendation operations.
 * Writes exactly one record per logical operation into music_raga_recommendation_history.
 * Audit failures are logged server-side and never break the operation itself.
 */
class RagaRecommendationAuditService
{
    public const SOURCE_ADMIN_LAB = 'ADMIN_LAB';
    public const SOURCE_PUBLIC_MUSIC = 'PUBLIC_MUSIC';
    public const SOURCE_PUBLIC_WEBSITE = 'PUBLIC_WEBSITE';
    public const SOURCE_MOBILE_APP = 'MOBILE_APP';
    public const SOURCE_SYSTEM = 'SYSTEM';

    public const ACTOR_ADMIN = 'ADMIN';
    public const ACTOR_CUSTOMER = 'CUSTOMER';
    public const ACTOR_GUEST = 'GUEST';

    public const MODE_MANUAL = 'MANUAL';
    public const MODE_BIRTH = 'BIRTH_DETAILS';

    public const ACTION_DASHA_BHUKTI = 'DASHA_BHUKTI';
    public const ACTION_QUESTION = 'QUESTION';
    public const ACTION_HOROSCOPE_CALCULATION = 'HOROSCOPE_CALCULATION';
    public const ACTION_LOAD_BHUKTI = 'LOAD_BHUKTI';
    public const ACTION_LOAD_COMPLETE_TIMELINE = 'LOAD_COMPLETE_TIMELINE';
    public const ACTION_RECALCULATE = 'RECALCULATE';
    public const ACTION_HISTORY_VIEW = 'HISTORY_VIEW';

    public const STATUS_SUCCESS = 'SUCCESS';
    public const STATUS_PARTIAL = 'PARTIAL';
    public const STATUS_NO_MATCH = 'NO_MATCH';
    public const STATUS_UNAVAILABLE = 'UNAVAILABLE';
    public const STATUS_VALIDATION_ERROR = 'VALIDATION_ERROR';
    public const STATUS_PROVIDER_ERROR = 'PROVIDER_ERROR';
    public const STATUS_SYSTEM_ERROR = 'SYSTEM_ERROR';

    /**
     * Derives actor + access source strictly from server-side authenticated context.
     * Frontend-supplied actor/source values are never trusted.
     */
    public function resolveActor(?Request $request, string $source = self::SOURCE_ADMIN_LAB): array
    {
        $user = $source === self::SOURCE_PUBLIC_MUSIC ? $request?->user('sanctum') : $request?->user();

        if ($user instanceof \App\Models\AdminUser) {
            return [
                'access_source' => $source,
                'actor_type' => self::ACTOR_ADMIN,
                'actor_id' => $user->getAuthIdentifier(),
            ];
        }

        if ($user !== null) {
            return [
                'access_source' => $source,
                'actor_type' => self::ACTOR_CUSTOMER,
                'actor_id' => $user->getAuthIdentifier(),
            ];
        }

        return [
            'access_source' => $source,
            'actor_type' => self::ACTOR_GUEST,
            'actor_id' => null,
        ];
    }

    public function newRequestId(): string
    {
        return 'raga-'.Str::uuid()->toString();
    }

    /**
     * Records one audit row. Never throws.
     *
     * @param array<string,mixed> $entry
     */
    public function log(array $entry): ?int
    {
        try {
            $row = MusicRagaRecommendationHistory::query()->create([
                'request_id' => $entry['request_id'] ?? null,
                'access_source' => $entry['access_source'] ?? self::SOURCE_ADMIN_LAB,
                'actor_type' => $entry['actor_type'] ?? self::ACTOR_ADMIN,
                'actor_id' => $entry['actor_id'] ?? null,
                'horoscope_history_id' => $entry['horoscope_history_id'] ?? null,
                'input_mode' => $entry['input_mode'] ?? self::MODE_MANUAL,
                'action_type' => $entry['action_type'],
                'lagna_code' => $entry['lagna_code'] ?? null,
                'question_code' => $entry['question_code'] ?? null,
                'input_json' => $this->json($entry['input'] ?? null),
                'result_json' => $this->json($entry['result'] ?? null),
                'matched_rule_id' => $entry['matched_rule_id'] ?? null,
                'status' => $entry['status'] ?? self::STATUS_SYSTEM_ERROR,
                'error_code' => $this->truncate($entry['error_code'] ?? null, 100),
                'error_message' => $this->truncate($entry['error_message'] ?? null, 1000),
                'http_status' => $entry['http_status'] ?? null,
                'api_call_count' => (int) ($entry['api_call_count'] ?? 0),
                'response_time_ms' => $entry['response_time_ms'] ?? null,
                'created_at' => now(),
            ]);

            return $row->id !== null ? (int) $row->id : null;
        } catch (Throwable $e) {
            Log::warning('Raga recommendation audit log failed', [
                'action_type' => $entry['action_type'] ?? null,
                'request_id' => $entry['request_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Maps a thrown exception to a sanitized audit status/code/message.
     */
    public function statusForException(Throwable $e): array
    {
        if ($e instanceof \Illuminate\Validation\ValidationException) {
            return [
                'status' => self::STATUS_VALIDATION_ERROR,
                'error_code' => 'VALIDATION_FAILED',
                'error_message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                'http_status' => 422,
            ];
        }

        if ($e instanceof \Illuminate\Http\Client\ConnectionException) {
            return [
                'status' => self::STATUS_PROVIDER_ERROR,
                'error_code' => 'PROVIDER_CONNECTION_ERROR',
                'error_message' => 'Astrology service is unavailable or timed out.',
                'http_status' => 504,
            ];
        }

        if ($e instanceof \RuntimeException && str_contains($e->getMessage(), 'AstrologyAPI')) {
            return [
                'status' => self::STATUS_PROVIDER_ERROR,
                'error_code' => 'PROVIDER_REQUEST_ERROR',
                'error_message' => $e->getMessage(),
                'http_status' => 502,
            ];
        }

        if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return [
                'status' => self::STATUS_SYSTEM_ERROR,
                'error_code' => 'RECORD_NOT_FOUND',
                'error_message' => 'Requested record was not found.',
                'http_status' => 404,
            ];
        }

        return [
            'status' => self::STATUS_SYSTEM_ERROR,
            'error_code' => 'SYSTEM_ERROR',
            'error_message' => 'An unexpected application error occurred.',
            'http_status' => 500,
        ];
    }

    /**
     * Maps a successful recommendation result payload to an audit status.
     */
    public function statusForResult(array $result): string
    {
        if (($result['found'] ?? null) === true) {
            return self::STATUS_SUCCESS;
        }

        $message = (string) ($result['message'] ?? '');

        if (str_contains($message, 'not yet available')) {
            return self::STATUS_UNAVAILABLE;
        }

        return self::STATUS_NO_MATCH;
    }

    /**
     * Extracts matched rule id from a recommendation result snapshot.
     */
    public function matchedRuleId(?array $result): ?int
    {
        $id = $result['matched_rule']['id'] ?? null;

        return $id !== null ? (int) $id : null;
    }

    /**
     * Builds a compact result snapshot preserving exact recommendation order,
     * repeated raga numbers, matched rule id and Excel reference.
     */
    public function resultSnapshot(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }

        $snapshot = [
            'found' => (bool) ($result['found'] ?? false),
            'recommendation_type' => $result['recommendation_type'] ?? null,
            'message' => $result['message'] ?? null,
            'input' => $result['input'] ?? null,
        ];

        if (!empty($result['matched_rule'])) {
            $rule = $result['matched_rule'];
            $snapshot['matched_rule'] = [
                'id' => $rule['id'] ?? null,
                'source_excel_reference' => $rule['source_excel_reference'] ?? null,
                'source_excel_row' => $rule['source_excel_row'] ?? null,
                'source_serial' => $rule['source_serial'] ?? null,
            ];
        }

        // Preserve exact order and duplicates.
        $snapshot['recommendations'] = array_map(
            fn (array $r) => [
                'position' => $r['position'] ?? null,
                'raga_number' => $r['raga_number'] ?? null,
                'raga_name_ta' => $r['raga_name_ta'] ?? null,
            ],
            array_values(array_filter((array) ($result['recommendations'] ?? []), 'is_array'))
        );

        return $snapshot;
    }

    private function json(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    private function truncate(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $s = trim((string) $value);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
