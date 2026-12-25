<?php

namespace App\Services;

use App\Models\MusicRagaCalculationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class RagaLabHistoryService
{
    public function __construct(private readonly RagaHoroscopeService $horoscopeService)
    {
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function calculateAndStore(array $input, int|string|null $adminId, string $accessSource = 'ADMIN_LAB'): array
    {
        $data = $this->horoscopeService->calculate($input);
        $history = $this->storeCalculation($input, $data, $adminId, $accessSource);
        $data['history_id'] = $history->id;
        $data['history_saved'] = true;
        return $data;
    }

    public function storeCalculation(array $input, array $data, int|string|null $adminId, string $accessSource = 'ADMIN_LAB'): MusicRagaCalculationHistory
    {
        return MusicRagaCalculationHistory::query()->create([
            'admin_user_id' => $adminId,
            'access_source' => $accessSource,
            'calculated_at' => CarbonImmutable::parse($data['calculated_at'] ?? now()),
            'calculation_timezone' => $data['calculation_timezone'] ?? 'Asia/Kolkata',
            'date_of_birth' => $input['date_of_birth'],
            'time_of_birth' => $input['time_of_birth'],
            'birth_timezone' => $input['timezone'],
            'place_of_birth' => $input['place_of_birth'] ?? null,
            'country' => $input['country'] ?? null,
            'country_code' => $input['country_code'] ?? null,
            'latitude' => $input['latitude'],
            'longitude' => $input['longitude'],
            'lagna_code' => $data['lagna']['code'] ?? null,
            'lagna_name_en' => $data['lagna']['name_en'] ?? null,
            'lagna_name_ta' => $data['lagna']['name_ta'] ?? null,
            'lagna_sign' => $data['lagna']['sign'] ?? null,
            'planetary_positions_json' => $data['planetary_positions'] ?? [],
            'planet_houses_json' => $data['planet_houses'] ?? [],
            'dasha_at_calculation_json' => $data['current_dasha'] ?? [],
            'bhukti_at_calculation_json' => $data['current_bhukti'] ?? [],
            'timeline_json' => $data['timeline'] ?? null,
            'dasha_bhukti_recommendation_json' => $data['dasha_bhukti_recommendation'] ?? null,
            'api_call_count' => (int) ($data['api_call_count'] ?? 0),
            'source' => $accessSource === 'PUBLIC_MUSIC' ? 'public_music' : 'raga_lab',
        ]);
    }

    public function list(array $filters): array
    {
        $query = MusicRagaCalculationHistory::query()->whereIn('access_source', ['ADMIN_LAB', 'PUBLIC_MUSIC'])->orderByDesc('calculated_at')->orderByDesc('id');

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('place_of_birth', 'like', '%'.$q.'%')
                    ->orWhere('date_of_birth', 'like', '%'.$q.'%')
                    ->orWhere('lagna_name_en', 'like', '%'.$q.'%');
            });
        }

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->paginate($perPage);
        $stats = app(RagaRetrievalReport::class)->byHoroscope($paginator->getCollection()->modelKeys());

        return [
            'items' => collect($paginator->items())->map(fn ($row) => $this->summarize($row) + ['retrievals' => $stats[$row->id]])->values()->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public function show(int $id): array
    {
        $row = MusicRagaCalculationHistory::query()->findOrFail($id);
        return $this->detail($row);
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function loadBhukti(int $id, string $mahaLord): array
    {
        $lock = Cache::lock("raga-lab-history:{$id}:timeline", 30);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['maha_lord' => ['Another timeline load is already in progress for this period. Please wait.']]);
        }

        try {
            $row = MusicRagaCalculationHistory::query()->findOrFail($id);
            $timeline = is_array($row->timeline_json) ? $row->timeline_json : ['mahadashas' => []];
            $planetHouses = is_array($row->planet_houses_json) ? $row->planet_houses_json : [];
            $asOf = $this->horoscopeService->businessDate();
            $birthPayload = $this->birthPayloadFromRow($row);

            $result = $this->horoscopeService->loadBhuktisForMahadasha($timeline, $birthPayload, $planetHouses, $mahaLord, $asOf);
            $timeline = $result['timeline'];
            $calls = (int) $result['api_calls'];

            $row->timeline_json = $timeline;
            $row->api_call_count = (int) $row->api_call_count + $calls;
            $row->save();

            $payload = [
                'history_id' => $row->id,
                'timeline' => $this->horoscopeService->refreshTimelineStatuses($timeline, $asOf),
                'api_calls_made' => $calls,
                'total_api_call_count' => (int) $row->api_call_count,
            ];
            if (!empty($result['error'])) {
                $payload['partial_error'] = $result['error'];
            }
            return $payload;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function loadCompleteTimeline(int $id): array
    {
        $lock = Cache::lock("raga-lab-history:{$id}:timeline", 60);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['timeline' => ['Another timeline load is already in progress. Please wait.']]);
        }

        try {
            $row = MusicRagaCalculationHistory::query()->findOrFail($id);
            $timeline = is_array($row->timeline_json) ? $row->timeline_json : ['mahadashas' => []];
            $planetHouses = is_array($row->planet_houses_json) ? $row->planet_houses_json : [];
            $asOf = $this->horoscopeService->businessDate();
            $birthPayload = $this->birthPayloadFromRow($row);

            $result = $this->horoscopeService->loadCompleteTimeline($timeline, $birthPayload, $planetHouses, $asOf);
            $timeline = $result['timeline'];
            $calls = (int) $result['api_calls'];

            $row->timeline_json = $timeline;
            $row->api_call_count = (int) $row->api_call_count + $calls;
            $row->save();

            return [
                'history_id' => $row->id,
                'timeline' => $this->horoscopeService->refreshTimelineStatuses($timeline, $asOf),
                'api_calls_made' => $calls,
                'total_api_call_count' => (int) $row->api_call_count,
                'errors' => $result['errors'] ?? [],
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function recalculate(int $id, int|string|null $adminId, string $accessSource = 'ADMIN_LAB'): array
    {
        $row = MusicRagaCalculationHistory::query()->findOrFail($id);
        $input = $this->birthInputFromRow($row);
        $data = $this->calculateAndStore($input, $adminId, $accessSource);
        $newId = (int) ($data['history_id'] ?? 0);
        $fresh = $newId > 0 ? MusicRagaCalculationHistory::query()->find($newId) : null;
        return $fresh ? $this->detail($fresh) : $data;
    }

    public function summarize(MusicRagaCalculationHistory $row): array
    {
        $dasha = is_array($row->dasha_at_calculation_json) ? $row->dasha_at_calculation_json : [];
        $bhukti = is_array($row->bhukti_at_calculation_json) ? $row->bhukti_at_calculation_json : [];
        return [
            'id' => $row->id,
            'access_source' => $row->access_source,
            'calculated_at' => $row->calculated_at?->toIso8601String(),
            'calculated_at_display' => $row->calculated_at?->format('Y-m-d H:i:s'),
            'date_of_birth' => optional($row->date_of_birth)->format('Y-m-d'),
            'time_of_birth' => (string) $row->time_of_birth,
            'place_of_birth' => $row->place_of_birth,
            'lagna' => [
                'code' => $row->lagna_code,
                'name_en' => $row->lagna_name_en,
                'name_ta' => $row->lagna_name_ta,
                'sign' => $row->lagna_sign,
            ],
            'dasha_at_calculation' => $dasha['lord_label'] ?? ($dasha['lord'] ?? null),
            'bhukti_at_calculation' => $bhukti['lord_label'] ?? ($bhukti['lord'] ?? null),
            'api_call_count' => (int) $row->api_call_count,
        ];
    }

    public function detail(MusicRagaCalculationHistory $row): array
    {
        $asOf = $this->horoscopeService->businessDate();
        $timeline = is_array($row->timeline_json) ? $row->timeline_json : null;
        if (is_array($timeline)) {
            $timeline = $this->horoscopeService->refreshTimelineStatuses($timeline, $asOf);
        }

        $dashaAtCalc = is_array($row->dasha_at_calculation_json) ? $row->dasha_at_calculation_json : [];
        $bhuktiAtCalc = is_array($row->bhukti_at_calculation_json) ? $row->bhukti_at_calculation_json : [];
        if (is_array($timeline)) {
            $dashaLord = (string) ($dashaAtCalc['lord'] ?? '');
            $bhuktiLord = (string) ($bhuktiAtCalc['lord'] ?? '');
            $dashaAtCalc = $this->horoscopeService->hydrateCurrentPeriodDates($dashaAtCalc, $timeline, $dashaLord);
            $bhuktiAtCalc = $this->horoscopeService->hydrateCurrentPeriodDates($bhuktiAtCalc, $timeline, $bhuktiLord, $dashaLord);
        }
        $activeNow = $this->activeNowFromTimeline($timeline, $asOf);

        return [
            'id' => $row->id,
            'access_source' => $row->access_source,
            'calculated_at' => $row->calculated_at?->toIso8601String(),
            'calculated_at_display' => $row->calculated_at?->format('Y-m-d H:i:s'),
            'calculation_timezone' => $row->calculation_timezone,
            'birth' => [
                'date_of_birth' => optional($row->date_of_birth)->format('Y-m-d'),
                'time_of_birth' => (string) $row->time_of_birth,
                'timezone' => $row->birth_timezone,
                'place_of_birth' => $row->place_of_birth,
                'country' => $row->country,
                'country_code' => $row->country_code,
                'latitude' => $row->latitude,
                'longitude' => $row->longitude,
            ],
            'lagna' => [
                'code' => $row->lagna_code,
                'name_en' => $row->lagna_name_en,
                'name_ta' => $row->lagna_name_ta,
                'sign' => $row->lagna_sign,
            ],
            'planetary_positions' => is_array($row->planetary_positions_json) ? $row->planetary_positions_json : [],
            'planet_houses' => is_array($row->planet_houses_json) ? $row->planet_houses_json : [],
            'dasha_at_calculation' => $dashaAtCalc,
            'bhukti_at_calculation' => $bhuktiAtCalc,
            'retrievals' => app(RagaRetrievalReport::class)->byHoroscope([$row->id])[$row->id],
            'active_now' => $activeNow,
            'timeline' => $timeline,
            'dasha_bhukti_recommendation' => $row->dasha_bhukti_recommendation_json,
            'api_call_count' => (int) $row->api_call_count,
        ];
    }

    private function activeNowFromTimeline(?array $timeline, string $asOf): array
    {
        if (!is_array($timeline)) {
            return ['available' => false, 'reason' => 'Timeline is not available. Recalculate to refresh timeline data.'];
        }
        $maha = null;
        $bhukti = null;
        foreach (($timeline['mahadashas'] ?? []) as $md) {
            if (($md['status'] ?? null) === 'current') {
                $maha = $md;
                foreach (($md['bhuktis'] ?? []) as $b) {
                    if (($b['status'] ?? null) === 'current') { $bhukti = $b; break; }
                }
                break;
            }
        }
        if (!$maha) {
            return ['available' => false, 'reason' => 'Stored timeline does not cover today ('.$asOf.'). Recalculate to refresh data.'];
        }
        if (!$bhukti) {
            $loaded = !empty($maha['bhuktis_loaded']);
            return [
                'available' => false,
                'reason' => $loaded
                    ? 'Current Bhukti could not be derived from stored timeline for today ('.$asOf.').'
                    : 'Current Mahadasha Bhukti details are not loaded yet. Load Bhukti details for the current Mahadasha.',
                'current_mahadasha' => $maha,
            ];
        }
        return ['available' => true, 'as_of_date' => $asOf, 'mahadasha' => $maha, 'bhukti' => $bhukti];
    }

    private function birthPayloadFromRow(MusicRagaCalculationHistory $row): array
    {
        return $this->horoscopeService->buildBirthPayload($this->birthInputFromRow($row));
    }

    private function birthInputFromRow(MusicRagaCalculationHistory $row): array
    {
        return [
            'date_of_birth' => optional($row->date_of_birth)->format('Y-m-d'),
            'time_of_birth' => substr((string) $row->time_of_birth, 0, 5),
            'timezone' => $row->birth_timezone,
            'latitude' => $row->latitude,
            'longitude' => $row->longitude,
            'place_of_birth' => $row->place_of_birth,
            'country' => $row->country,
            'country_code' => $row->country_code,
        ];
    }
}
