<?php

namespace App\Services;

use App\Models\MusicRagaApiHistory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RagaApiAuditService
{
    public function enabledPayloadCapture(): bool
    {
        return (bool) config('services.raga_lab_audit.capture_api_payloads', false);
    }

    public function retentionDays(): int
    {
        return max(1, (int) config('services.raga_lab_audit.payload_retention_days', 30));
    }

    public function newRequestId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $requestPayload
     */
    public function record(array $meta, array $requestPayload, mixed $responsePayload, array $result): void
    {
        try {
            $public = ($meta['access_source'] ?? null) === 'PUBLIC_MUSIC';
            $capture = !$public && $this->enabledPayloadCapture();
            $expiresAt = $capture ? now()->addDays($this->retentionDays()) : null;

            MusicRagaApiHistory::query()->create([
                'request_id' => $meta['request_id'],
                'horoscope_history_id' => $meta['horoscope_history_id'] ?? null,
                'recommendation_history_id' => $meta['recommendation_history_id'] ?? null,
                'access_source' => $meta['access_source'] ?? 'ADMIN_LAB',
                'provider' => $meta['provider'] ?? 'AstrologyAPI',
                'api_name' => $meta['api_name'] ?? 'unknown',
                'attempt_no' => max(1, (int) ($meta['attempt_no'] ?? 1)),
                'request_payload' => $capture ? $this->encodePayload($this->sanitize($requestPayload)) : null,
                'response_payload' => $capture ? $this->encodePayload($this->sanitizePayloadValue($responsePayload)) : null,
                'http_status' => $result['http_status'] ?? null,
                'status' => $result['status'] ?? 'FAILED',
                'error_code' => $this->truncate($result['error_code'] ?? null, 100),
                'error_message' => $public ? null : $this->truncate($result['error_message'] ?? null, 1000),
                'response_time_ms' => $result['response_time_ms'] ?? null,
                'response_size_bytes' => $result['response_size_bytes'] ?? null,
                'payload_expires_at' => $expiresAt,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Raga API audit log failed', [
                'request_id' => $meta['request_id'] ?? null,
                'api_name' => $meta['api_name'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function linkRequest(string $requestId, ?int $recommendationHistoryId = null, ?int $horoscopeHistoryId = null): void
    {
        try {
            $updates = array_filter([
                'recommendation_history_id' => $recommendationHistoryId,
                'horoscope_history_id' => $horoscopeHistoryId,
            ], fn ($v) => $v !== null);
            if (!$updates) {
                return;
            }
            MusicRagaApiHistory::query()->where('request_id', $requestId)->update($updates);
        } catch (Throwable $e) {
            Log::warning('Raga API audit link failed', ['request_id' => $requestId, 'error' => $e->getMessage()]);
        }
    }

    public function decodePayload(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (str_starts_with($value, 'enc:v1:')) {
            try {
                $json = Crypt::decryptString(substr($value, 7));
                return json_decode($json, true);
            } catch (Throwable $e) {
                return ['_error' => 'Payload could not be decrypted.', '_reason' => 'decrypt_failed'];
            }
        }
        // Legacy/plain JSON fallback (should not contain secrets; kept for robustness)
        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $value;
        }
    }

    public function payloadStatus(?string $value, $expiresAt): array
    {
        if ($value === null || $value === '') {
            return ['available' => false, 'reason' => 'Payload was not captured (capture disabled or not available).'];
        }
        if ($expiresAt !== null && now()->greaterThan($expiresAt)) {
            return ['available' => false, 'reason' => 'Payload has expired per retention policy.'];
        }
        return ['available' => true, 'reason' => null];
    }

    private function encodePayload(mixed $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = json_encode(['_error' => 'Payload could not be serialized.']);
        }
        return 'enc:v1:' . Crypt::encryptString((string) $json);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function sanitize(array $payload): array
    {
        $blocked = ['api_key','apikey','authorization','auth','token','access_token','password','secret','cookie','cookies','x-api-key'];
        $out = [];
        foreach ($payload as $k => $v) {
            $lk = strtolower((string) $k);
            if (in_array($lk, $blocked, true)) {
                $out[$k] = '[REDACTED]';
                continue;
            }
            $out[$k] = $this->sanitizePayloadValue($v);
        }
        return $out;
    }

    private function sanitizePayloadValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $lk = is_string($k) ? strtolower($k) : '';
                if (in_array($lk, ['api_key','apikey','authorization','auth','token','access_token','password','secret','cookie','cookies','x-api-key'], true)) {
                    $out[$k] = '[REDACTED]';
                } else {
                    $out[$k] = $this->sanitizePayloadValue($v);
                }
            }
            return $out;
        }
        if (is_string($value) && strlen($value) > 20000) {
            return substr($value, 0, 20000) . '...[TRUNCATED]';
        }
        return $value;
    }

    private function truncate(mixed $value, int $max): ?string
    {
        if ($value === null) return null;
        $s = trim((string) $value);
        if ($s === '') return null;
        return mb_substr($s, 0, $max);
    }
}
