<?php

namespace App\Services;

use App\Models\PredictionRequest;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

class PredictionRequestProcessor
{
    public function __construct(
        private readonly AstrologyApiService $astrologyApiService,
        private readonly PredictionCacheService $predictionCacheService
    ) {
    }

    /**
     * @throws ConnectionException
     * @throws Throwable
     */
    public function processPast(PredictionRequest $predictionRequest, array $predictionInput, array $birthPayload): bool
    {
        return $this->predictionCacheService->lock(
            (string) $predictionRequest->chart_fingerprint,
            function () use ($birthPayload, $predictionInput, $predictionRequest): bool {
                $reusableRequest = $this->predictionCacheService->findReusableCompleted(
                    (string) $predictionRequest->chart_fingerprint,
                    $predictionRequest->id
                );

                if ($reusableRequest) {
                    $this->predictionCacheService->copyReusableAstrologyData($predictionRequest, $reusableRequest);

                    return true;
                }

                $predictionRequest->update($this->fetchPastData($predictionInput, $birthPayload) + [
                    'status' => 'completed',
                    'error_message' => null,
                    'completed_at' => now(),
                ]);

                return false;
            }
        );
    }

    public function recoverPastData(PredictionRequest $request): void
    {
        if ($request->normalized_astrology_data && $request->raw_astrology_response) {
            return;
        }

        $input = $request->only(['full_name', 'time_of_birth', 'timezone', 'place_of_birth',
            'country', 'country_code', 'latitude', 'longitude']);
        $input['date_of_birth'] = $request->date_of_birth->toDateString();
        $payload = $request->birth_payload;
        if (! is_array($payload) || array_diff(['day', 'month', 'year', 'hour', 'min', 'lat', 'lon', 'tzone'], array_keys($payload))) {
            throw new \InvalidArgumentException('Saved birth details are incomplete.');
        }

        // Keep the request failed until a result exists. A generation retry can reuse this data.
        $request->update($this->fetchPastData($input, $payload));
    }

    private function fetchPastData(array $predictionInput, array $birthPayload): array
    {
        $rawResponse = $this->astrologyApiService->fetchPastPredictionBundle($birthPayload);
        $normalizedData = $this->astrologyApiService->normalizePastPredictionData($rawResponse, [
            'full_name' => $predictionInput['full_name'],
            'date_of_birth' => $predictionInput['date_of_birth'],
            'time_of_birth' => $predictionInput['time_of_birth'],
            'timezone' => $predictionInput['timezone'],
            'place_of_birth' => $predictionInput['place_of_birth'],
            'country' => $predictionInput['country'] ?? null,
            'country_code' => $predictionInput['country_code'],
            'latitude' => (float) $predictionInput['latitude'],
            'longitude' => (float) $predictionInput['longitude'],
        ]);

        return [
            'raw_astrology_response' => $rawResponse,
            'normalized_astrology_data' => $normalizedData,
            'api_call_count' => $this->astrologyApiService->pastPredictionApiCallCount(),
            'cache_hit' => false,
            'reused_from_request_id' => null,
        ];
    }

    public function markFailed(PredictionRequest $predictionRequest, Throwable $exception): void
    {
        $predictionRequest->update([
            'status' => 'failed',
            'error_message' => $exception->getMessage(),
        ]);
    }
}
