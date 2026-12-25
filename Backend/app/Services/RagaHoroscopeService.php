<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orchestrates the existing AstrologyAPI client and the RagaRecommendationService
 * for birth-detail-based horoscope testing. Independent of HTTP/auth.
 */
class RagaHoroscopeService
{
    public const REQUIRED_PLANETS = ['sun', 'moon', 'mars', 'mercury', 'jupiter', 'venus', 'saturn', 'rahu', 'ketu'];

    public const BASE_API_CALL_COUNT = 3;
    public const TIMELINE_API_CALL_COUNT = 2; // major_vdasha + current mahadasha sub_vdasha

    /**
     * Verified provider timestamp format: d-m-Y H:i with non-padded components
     * (e.g. "5-1-1970  9:5", "18-9-2022  1:17"). Whitespace is normalized before matching.
     */
    private const PROVIDER_TIMESTAMP_PATTERN = '/^(\d{1,2})-(\d{1,2})-(\d{4})\s+(\d{1,2}):(\d{1,2})$/u';

    private const SIGN_ORDER = [
        'aries', 'taurus', 'gemini', 'cancer', 'leo', 'virgo',
        'libra', 'scorpio', 'sagittarius', 'capricorn', 'aquarius', 'pisces',
    ];

    private const WRITING_SYSTEM_LAGNA_OVERRIDES = [
        'dhanus' => 'dhanusu',
        'makaram' => 'magaram',
    ];

    public function __construct(
        private readonly AstrologyApiService $astrologyApiService,
        private readonly RagaRecommendationService $recommendationService
    ) {
    }

    /**
     * Calculates horoscope + current dasha/bhukti + timeline (optimized: 5 calls normally).
     * Timeline fetch failures are returned as partial timeline errors (horoscope is preserved).
     *
     * @throws ValidationException
     * @throws Throwable
     */
    public function calculate(array $input, bool $includeTimeline = true): array
    {
        $birthPayload = $this->astrologyApiService->buildBirthPayload($input);
        $raw = $this->astrologyApiService->fetchRagaHoroscopeBundle($birthPayload);
        $apiCallCount = self::BASE_API_CALL_COUNT;

        $astroDetails = is_array($raw['astro_details'] ?? null) ? $raw['astro_details'] : [];
        $planetRows = $this->astrologyApiService->extractPlanets(is_array($raw['planets'] ?? null) ? $raw['planets'] : []);
        $currentDasha = is_array($raw['current_vdasha'] ?? null) ? $raw['current_vdasha'] : [];

        $config = $this->recommendationService->config();
        $supportedLagnas = collect($config['lagnas'] ?? [])->keyBy('code');
        $ascendantSign = $this->firstNonEmpty([$astroDetails['ascendant'] ?? null, $this->ascendantSignFromPlanets($planetRows)]);

        if ($ascendantSign === null || !in_array(strtolower($ascendantSign), self::SIGN_ORDER, true)) {
            throw ValidationException::withMessages([
                'horoscope' => ['AstrologyAPI did not return a valid Ascendant/Lagnam.'],
            ]);
        }

        $lagnaCode = $this->resolveLagnaCode($ascendantSign, $supportedLagnas->keys()->all());
        $lagna = $supportedLagnas->get($lagnaCode);

        $planets = $this->normalizePlanetaryPositions($planetRows, $ascendantSign);
        $planetHouses = [];
        foreach ($planets as $planet) {
            $planetHouses[$planet['planet']] = $planet['house'];
        }

        $businessTimezone = (string) config('services.business_timezone', 'Asia/Kolkata');
        $now = CarbonImmutable::now($businessTimezone);
        $calculationDate = $now->toDateString();

        $dashaLord = $this->normalizePlanetName(data_get($currentDasha, 'major.planet'));
        $bhuktiLord = $this->normalizePlanetName(data_get($currentDasha, 'minor.planet'));

        if ($dashaLord === null || $bhuktiLord === null) {
            throw ValidationException::withMessages([
                'horoscope' => ['Current Vimshottari Dasha or Bhukti lord was missing from the AstrologyAPI response.'],
            ]);
        }

        $dasha = $this->buildPeriod('Mahadasha', $dashaLord, $planetHouses[$dashaLord], data_get($currentDasha, 'major'), $calculationDate);
        $bhukti = $this->buildPeriod('Antardasha', $bhuktiLord, $planetHouses[$bhuktiLord], data_get($currentDasha, 'minor'), $calculationDate);

        $dashaAvailableLagnas = $config['availability']['dasha_bhukti_lagnas'] ?? [];
        $dashaAvailable = in_array($lagnaCode, $dashaAvailableLagnas, true);

        $dashaRecommendation = null;
        $dashaMessage = null;

        if (!$dashaAvailable) {
            $dashaMessage = 'Recommendation data for this Lagnam is not yet available.';
        } else {
            try {
                $dashaRecommendation = $this->recommendationService->recommendDashaBhukti([
                    'lagna_code' => $lagnaCode,
                    'dasha_lord' => $dashaLord,
                    'dasha_house' => $dasha['house'],
                    'bhukti_lord' => $bhuktiLord,
                    'bhukti_house' => $bhukti['house'],
                ]);
                if (!$dashaRecommendation['found']) {
                    $dashaMessage = $dashaRecommendation['message'] ?? 'No exact matching recommendation rule was found.';
                }
            } catch (ValidationException $e) {
                $message = (string) collect($e->errors())->flatten()->first();
                if (str_contains($message, 'not yet available')) {
                    $dashaMessage = $message;
                } else {
                    throw $e;
                }
            }
        }

        $timeline = null;
        if ($includeTimeline) {
            [$timeline, $timelineCalls] = $this->fetchInitialTimeline($birthPayload, $planetHouses, $dashaLord, $bhuktiLord, $calculationDate);
            $apiCallCount += $timelineCalls;

            // Populate missing/invalid current-period dates from the validated matching timeline periods.
            [$dasha, $bhukti] = $this->hydrateCurrentPeriodsFromTimeline($dasha, $bhukti, $timeline, $dashaLord, $bhuktiLord);
        }

        return [
            'lagna' => [
                'code' => $lagnaCode,
                'name_en' => $lagna['name_en'] ?? ucfirst($lagnaCode),
                'name_ta' => $lagna['name_ta'] ?? null,
                'zodiac_symbol' => $lagna['zodiac_symbol'] ?? null,
                'sign' => $ascendantSign,
            ],
            'planetary_positions' => $planets,
            'planet_houses' => $planetHouses,
            'current_dasha' => $dasha,
            'current_bhukti' => $bhukti,
            'calculation_date' => $calculationDate,
            'calculation_timezone' => $businessTimezone,
            'calculated_at' => $now->toIso8601String(),
            'dasha_bhukti_availability' => [
                'available' => $dashaAvailable,
                'available_lagnas' => array_values($dashaAvailableLagnas),
            ],
            'dasha_bhukti_recommendation' => $dashaRecommendation,
            'dasha_bhukti_message' => $dashaMessage,
            'timeline' => $timeline,
            'api_call_count' => $apiCallCount,
        ];
    }

    /**
     * @return array{0: array, 1: int}
     */
    public function fetchInitialTimeline(array $birthPayload, array $planetHouses, string $currentDashaLord, string $currentBhuktiLord, string $asOfDate): array
    {
        $calls = 0;
        $timeline = [
            'mahadashas' => [],
            'current_mahadasha_lord' => $currentDashaLord,
            'current_antardasha_lord' => $currentBhuktiLord,
            'as_of_date' => $asOfDate,
            'timeline_fetched' => false,
            'warnings' => [],
            'errors' => [],
        ];

        try {
            $major = $this->astrologyApiService->fetchMajorVdasha($birthPayload);
            $calls++;
            $timeline['timeline_fetched'] = true;
        } catch (Throwable $e) {
            $calls++; // the provider request was attempted (failed calls count as actual calls)
            $timeline['errors'][] = 'Unable to load Mahadasha timeline: '.$e->getMessage();
            return [$this->finalizeTimeline($timeline), $calls];
        }

        $majorRows = $this->extractVdashaRows($major);
        foreach ($majorRows as $row) {
            $lord = $this->normalizePlanetName($row['planet'] ?? null);
            if ($lord === null) {
                continue;
            }
            $range = $this->normalizeProviderDateRange($row);
            $start = $range['start'];
            $end = $range['end'];
            $timeline['mahadashas'][] = [
                'lord' => $lord,
                'lord_label' => ucfirst($lord),
                'house' => $planetHouses[$lord] ?? null,
                'start' => $start?->format('Y-m-d H:i'),
                'end' => $end?->format('Y-m-d H:i'),
                'start_date' => $start?->toDateString(),
                'end_date' => $end?->toDateString(),
                'date_issues' => $range['issues'],
                'status' => $this->statusForPeriod($start?->toDateString(), $end?->toDateString(), $asOfDate),
                'bhuktis' => [],
                'bhuktis_loaded' => false,
                'bhuktis_error' => null,
            ];
        }

        // Ensure current MD exists in timeline (provider mismatch safety).
        $hasCurrent = collect($timeline['mahadashas'])->contains(fn ($m) => $m['lord'] === $currentDashaLord);
        if (!$hasCurrent) {
            $timeline['errors'][] = 'Current Mahadasha was not found in the major timeline response.';
        }

        // Load only current Mahadasha bhuktis (optimized: 1 call).
        foreach ($timeline['mahadashas'] as &$md) {
            if ($md['lord'] !== $currentDashaLord) {
                continue;
            }
            try {
                $sub = $this->astrologyApiService->fetchSubVdasha($birthPayload, $md['lord']);
                $calls++;
                $md['bhuktis'] = $this->normalizeBhuktis($this->extractVdashaRows($sub), $planetHouses, $currentBhuktiLord, $asOfDate);
                $md['bhuktis_loaded'] = true;
                $md['bhuktis_error'] = null;
            } catch (Throwable $e) {
                $calls++; // request attempted
                $md['bhuktis_loaded'] = false;
                $md['bhuktis_error'] = 'Unable to load Bhukti details: '.$e->getMessage();
                $timeline['errors'][] = "Bhukti timeline unavailable for {$md['lord_label']}.";
            }
            break;
        }
        unset($md);

        return [$this->finalizeTimeline($timeline), $calls];
    }

    /**
     * Loads bhuktis for one Mahadasha (1 external API call). Returns updated timeline.
     *
     * @return array{timeline: array, api_calls: int}
     * @throws ValidationException
     * @throws Throwable
     */
    public function loadBhuktisForMahadasha(array $timeline, array $birthPayload, array $planetHouses, string $mahaLord, string $asOfDate): array
    {
        $mahaLord = $this->normalizePlanetName($mahaLord);
        if ($mahaLord === null) {
            throw ValidationException::withMessages(['maha_lord' => ['Invalid Mahadasha lord.']]);
        }

        $found = false;
        foreach (($timeline['mahadashas'] ?? []) as $i => $md) {
            if (($md['lord'] ?? null) !== $mahaLord) {
                continue;
            }
            $found = true;
            if (!empty($md['bhuktis_loaded'])) {
                return ['timeline' => $this->finalizeTimeline($timeline), 'api_calls' => 0];
            }

            try {
                $sub = $this->astrologyApiService->fetchSubVdasha($birthPayload, $mahaLord);
            } catch (Throwable $e) {
                $timeline['mahadashas'][$i]['bhuktis_loaded'] = false;
                $timeline['mahadashas'][$i]['bhuktis_error'] = 'Unable to load Bhukti details: '.$e->getMessage();
                $timeline['errors'] = array_values(array_unique(array_merge($timeline['errors'] ?? [], ["Bhukti timeline unavailable for ".ucfirst($mahaLord)."."])));
                return ['timeline' => $this->finalizeTimeline($timeline), 'api_calls' => 1, 'error' => $e->getMessage()];
            }
            $currentBhukti = (string) ($timeline['current_antardasha_lord'] ?? '');
            $timeline['mahadashas'][$i]['bhuktis'] = $this->normalizeBhuktis($this->extractVdashaRows($sub), $planetHouses, $currentBhukti, $asOfDate);
            $timeline['mahadashas'][$i]['bhuktis_loaded'] = true;
            $timeline['mahadashas'][$i]['bhuktis_error'] = null;
            $timeline['errors'] = array_values(array_filter($timeline['errors'] ?? [], fn ($e) => !str_contains((string) $e, ucfirst($mahaLord))));
            return ['timeline' => $this->finalizeTimeline($timeline), 'api_calls' => 1];
        }

        if (!$found) {
            throw ValidationException::withMessages(['maha_lord' => ['The selected Mahadasha was not found in the saved timeline.']]);
        }

        return ['timeline' => $this->finalizeTimeline($timeline), 'api_calls' => 0];
    }

    /**
     * @return array{timeline: array, api_calls: int, errors: array<int,string>}
     */
    public function loadCompleteTimeline(array $timeline, array $birthPayload, array $planetHouses, string $asOfDate): array
    {
        $calls = 0;
        $errors = [];
        foreach (($timeline['mahadashas'] ?? []) as $i => $md) {
            if (!empty($md['bhuktis_loaded'])) {
                continue;
            }
            $lord = (string) ($md['lord'] ?? '');
            try {
                $sub = $this->astrologyApiService->fetchSubVdasha($birthPayload, $lord);
                $calls++;
                $currentBhukti = (string) ($timeline['current_antardasha_lord'] ?? '');
                $timeline['mahadashas'][$i]['bhuktis'] = $this->normalizeBhuktis($this->extractVdashaRows($sub), $planetHouses, $currentBhukti, $asOfDate);
                $timeline['mahadashas'][$i]['bhuktis_loaded'] = true;
                $timeline['mahadashas'][$i]['bhuktis_error'] = null;
            } catch (Throwable $e) {
                $calls++; // attempted
                $timeline['mahadashas'][$i]['bhuktis_error'] = 'Unable to load Bhukti details: '.$e->getMessage();
                $errors[] = "Bhukti timeline unavailable for ".ucfirst($lord).".";
            }
        }
        $timeline['errors'] = array_values(array_unique(array_merge(
            array_filter($timeline['errors'] ?? [], fn ($e) => !str_contains((string) $e, 'Bhukti timeline unavailable')),
            $errors
        )));
        return ['timeline' => $this->finalizeTimeline($timeline), 'api_calls' => $calls, 'errors' => $errors];
    }

    public function finalizeTimeline(array $timeline): array
    {
        $mahadashas = array_values($timeline['mahadashas'] ?? []);
        $total = count($mahadashas);
        $loaded = count(array_filter($mahadashas, fn ($m) => !empty($m['bhuktis_loaded'])));
        $timeline['mahadashas'] = $mahadashas;
        $timeline['total_mahadashas'] = $total;
        $timeline['loaded_bhukti_count'] = $loaded;
        $timeline['remaining_bhukti_count'] = max(0, $total - $loaded);
        $timeline['is_complete'] = $total > 0 && $loaded >= $total;
        $timeline['timeline_fetched'] = (bool) ($timeline['timeline_fetched'] ?? ($total > 0));
        $timeline['warnings'] = $this->collectTimelineWarnings($mahadashas, $timeline['timeline_fetched']);
        $timeline['dates_complete'] = $timeline['warnings'] === []
            && $this->timelineDatesComplete($mahadashas, $timeline['timeline_fetched']);
        $timeline['dates_status'] = !$timeline['timeline_fetched']
            ? 'UNAVAILABLE'
            : ($timeline['dates_complete'] ? 'COMPLETE' : 'INCOMPLETE');
        return $timeline;
    }

    public function refreshTimelineStatuses(array $timeline, string $asOfDate): array
    {
        $currentMaha = null;
        $currentBhukti = null;
        $mahadashas = is_array($timeline['mahadashas'] ?? null) ? $timeline['mahadashas'] : [];

        foreach ($mahadashas as &$md) {
            $md['status'] = $this->statusForPeriod($md['start_date'] ?? null, $md['end_date'] ?? null, $asOfDate);
            if ($md['status'] === 'current') {
                $currentMaha = $md['lord'] ?? null;
            }
            $bhuktis = is_array($md['bhuktis'] ?? null) ? $md['bhuktis'] : [];
            foreach ($bhuktis as &$b) {
                $b['status'] = $this->statusForPeriod($b['start_date'] ?? null, $b['end_date'] ?? null, $asOfDate);
                if ($md['status'] === 'current' && $b['status'] === 'current') {
                    $currentBhukti = $b['lord'] ?? null;
                }
            }
            unset($b);
            $md['bhuktis'] = $bhuktis;
        }
        unset($md);

        $timeline['mahadashas'] = $mahadashas;
        $timeline['current_mahadasha_lord_as_of'] = $currentMaha;
        $timeline['current_antardasha_lord_as_of'] = $currentBhukti;
        $timeline['as_of_date'] = $asOfDate;
        return $this->finalizeTimeline($timeline);
    }

    private function normalizeBhuktis(array $rows, array $planetHouses, string $currentBhuktiLord, string $asOfDate): array
    {
        $out = [];
        foreach ($rows as $row) {
            $lord = $this->normalizePlanetName($row['planet'] ?? null);
            if ($lord === null) {
                continue;
            }
            $range = $this->normalizeProviderDateRange($row);
            $start = $range['start'];
            $end = $range['end'];
            $out[] = [
                'lord' => $lord,
                'lord_label' => ucfirst($lord),
                'house' => $planetHouses[$lord] ?? null,
                'start' => $start?->format('Y-m-d H:i'),
                'end' => $end?->format('Y-m-d H:i'),
                'start_date' => $start?->toDateString(),
                'end_date' => $end?->toDateString(),
                'date_issues' => $range['issues'],
                'status' => $this->statusForPeriod($start?->toDateString(), $end?->toDateString(), $asOfDate),
            ];
        }
        return $out;
    }

    private function extractVdashaRows(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }
        // major_vdasha/sub_vdasha may be a plain list or wrapped.
        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }
        foreach (['data', 'major_vdasha', 'sub_vdasha', 'antardashas'] as $key) {
            $v = $payload[$key] ?? null;
            if (is_array($v) && array_is_list($v)) {
                return array_values(array_filter($v, 'is_array'));
            }
        }
        // sometimes keyed by planet name
        $rows = array_values(array_filter($payload, 'is_array'));
        return array_is_list($rows) ? $rows : [];
    }

    private function statusForPeriod(?string $startDate, ?string $endDate, string $asOfDate): string
    {
        // Parse as date-only in the business timezone so status comparisons are stable.
        // A single boundary is used only when it is sufficient to prove Past or Upcoming.
        try {
            $tz = $this->businessTimezone();
            $asOf = CarbonImmutable::createFromFormat('!Y-m-d', $asOfDate, $tz);
            $start = ($startDate !== null && trim($startDate) !== '')
                ? CarbonImmutable::createFromFormat('!Y-m-d', $startDate, $tz)
                : null;
            $end = ($endDate !== null && trim($endDate) !== '')
                ? CarbonImmutable::createFromFormat('!Y-m-d', $endDate, $tz)
                : null;
        } catch (Throwable) {
            return 'unknown';
        }

        if (! $asOf instanceof CarbonImmutable || $start === false || $end === false) {
            return 'unknown';
        }
        if ($start === null && $end === null) {
            return 'unknown';
        }
        if ($start instanceof CarbonImmutable && $end instanceof CarbonImmutable && $end->lt($start)) {
            return 'unknown';
        }
        if ($end instanceof CarbonImmutable && $asOf->gt($end)) {
            return 'past';
        }
        if ($start instanceof CarbonImmutable && $asOf->lt($start)) {
            return 'upcoming';
        }
        if ($start instanceof CarbonImmutable && $end instanceof CarbonImmutable) {
            return 'current';
        }
        return 'unknown';
    }

    /**
     * Populate missing/invalid period dates from a validated matching timeline period.
     * Never fabricates dates: only copies complete, validated timeline periods.
     * When $mahaLord is provided, $lord is resolved as a Bhukti inside that Mahadasha.
     */
    public function hydrateCurrentPeriodDates(array $period, array $timeline, string $lord, ?string $mahaLord = null): array
    {
        if ($lord === '') {
            return $period;
        }

        $mahadashas = is_array($timeline['mahadashas'] ?? null) ? $timeline['mahadashas'] : [];
        $source = null;

        if ($mahaLord === null) {
            foreach ($mahadashas as $md) {
                if (($md['lord'] ?? null) === $lord) {
                    $source = $md;
                    break;
                }
            }
        } else {
            foreach ($mahadashas as $md) {
                if (($md['lord'] ?? null) !== $mahaLord) {
                    continue;
                }
                if (!empty($md['bhuktis_loaded']) && is_array($md['bhuktis'] ?? null)) {
                    foreach ($md['bhuktis'] as $bhukti) {
                        if (($bhukti['lord'] ?? null) === $lord) {
                            $source = $bhukti;
                            break 2;
                        }
                    }
                }
                break;
            }
        }

        if (!is_array($source)) {
            return $period;
        }
        if ($this->effectiveDateIssues($source) !== [] || empty($source['start']) || empty($source['end'])) {
            return $period;
        }

        $issues = $this->effectiveDateIssues($period);
        $rangeIssue = in_array('end_before_start', $issues, true);
        $needsStart = $rangeIssue || empty($period['start']) || in_array('start_missing', $issues, true) || in_array('start_invalid', $issues, true);
        $needsEnd = $rangeIssue || empty($period['end']) || in_array('end_missing', $issues, true) || in_array('end_invalid', $issues, true);

        if (!$needsStart && !$needsEnd) {
            return $period;
        }

        if ($needsStart) {
            $period['start'] = $source['start'];
            $period['start_date'] = $source['start_date'];
        }
        if ($needsEnd) {
            $period['end'] = $source['end'];
            $period['end_date'] = $source['end_date'];
        }

        $period['date_issues'] = $this->issuesForNormalizedPeriod($period);

        return $period;
    }

    private function hydrateCurrentPeriodsFromTimeline(array $dasha, array $bhukti, array $timeline, string $dashaLord, string $bhuktiLord): array
    {
        $dasha = $this->hydrateCurrentPeriodDates($dasha, $timeline, $dashaLord);
        $bhukti = $this->hydrateCurrentPeriodDates($bhukti, $timeline, $bhuktiLord, $dashaLord);

        return [$dasha, $bhukti];
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?string}
     */
    private function parseProviderDateField(mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [null, 'missing'];
        }
        if (!is_string($value)) {
            return [null, 'invalid'];
        }

        $parsed = $this->parseProviderTimestamp($value);

        return $parsed === null ? [null, 'invalid'] : [$parsed, null];
    }

    /**
     * @return array{start: ?CarbonImmutable, end: ?CarbonImmutable, issues: array<int,string>}
     */
    private function normalizeProviderDateRange(array $row): array
    {
        [$start, $startIssue] = $this->parseProviderDateField($row['start'] ?? null);
        [$end, $endIssue] = $this->parseProviderDateField($row['end'] ?? null);

        $issues = [];
        if ($startIssue !== null) {
            $issues[] = 'start_'.$startIssue;
        }
        if ($endIssue !== null) {
            $issues[] = 'end_'.$endIssue;
        }
        if ($issues === [] && $start !== null && $end !== null && $end->lt($start)) {
            $issues[] = 'end_before_start';
        }

        return ['start' => $start, 'end' => $end, 'issues' => $issues];
    }

    /**
     * @return array<int,string>
     */
    private function effectiveDateIssues(array $period): array
    {
        $issues = [];
        if (isset($period['date_issues']) && is_array($period['date_issues'])) {
            $issues = array_values(array_filter($period['date_issues'], 'is_string'));
        }
        if ($issues === []) {
            $issues = $this->issuesForNormalizedPeriod($period);
        }

        return $issues;
    }

    /**
     * @return array<int,string>
     */
    private function issuesForNormalizedPeriod(array $period): array
    {
        $issues = [];
        $start = $period['start'] ?? null;
        $end = $period['end'] ?? null;

        if (!is_string($start) || $start === '') {
            $issues[] = 'start_missing';
        }
        if (!is_string($end) || $end === '') {
            $issues[] = 'end_missing';
        }
        if ($issues === [] && strcmp((string) $end, (string) $start) < 0) {
            $issues[] = 'end_before_start';
        }

        return $issues;
    }

    /**
     * @param array<int,string> $issues
     * @return array<int,string>
     */
    private function dateIssueWarnings(string $label, array $issues): array
    {
        $warnings = [];
        foreach ($issues as $issue) {
            $warnings[] = match ($issue) {
                'start_missing' => "{$label}: start date is missing from the provider response.",
                'start_invalid' => "{$label}: start date uses an invalid or unsupported provider format.",
                'end_missing' => "{$label}: end date is missing from the provider response.",
                'end_invalid' => "{$label}: end date uses an invalid or unsupported provider format.",
                'end_before_start' => "{$label}: end date is earlier than start date.",
                default => "{$label}: date data is incomplete ({$issue}).",
            };
        }

        return $warnings;
    }

    /**
     * @return array<int,string>
     */
    private function collectTimelineWarnings(array $mahadashas, bool $timelineFetched): array
    {
        $warnings = [];
        if ($timelineFetched && $mahadashas === []) {
            $warnings[] = 'The provider returned an empty Mahadasha timeline.';
        }

        $prevEnd = null;
        $prevLabel = null;

        foreach ($mahadashas as $md) {
            $mdLabel = 'Mahadasha '.($md['lord_label'] ?? ucfirst((string) ($md['lord'] ?? 'unknown')));
            $warnings = array_merge($warnings, $this->dateIssueWarnings($mdLabel, $this->effectiveDateIssues($md)));

            $start = $md['start'] ?? null;
            $end = $md['end'] ?? null;

            if ($prevEnd !== null && is_string($start) && $start !== '' && $prevEnd !== $start) {
                $warnings[] = "Mahadasha timeline boundary mismatch between {$prevLabel} end and {$mdLabel} start.";
            }

            if (!empty($md['bhuktis_loaded'])) {
                $bhuktis = is_array($md['bhuktis'] ?? null) ? array_values(array_filter($md['bhuktis'], 'is_array')) : [];
                if ($bhuktis === []) {
                    $warnings[] = "{$mdLabel}: the loaded Bhukti timeline is empty.";
                }

                $prevBhuktiEnd = null;
                $prevBhuktiLabel = null;
                foreach ($bhuktis as $bhukti) {
                    $bhuktiLabel = $mdLabel.' / Bhukti '.($bhukti['lord_label'] ?? ucfirst((string) ($bhukti['lord'] ?? 'unknown')));
                    $warnings = array_merge($warnings, $this->dateIssueWarnings($bhuktiLabel, $this->effectiveDateIssues($bhukti)));

                    $bStart = $bhukti['start'] ?? null;
                    $bEnd = $bhukti['end'] ?? null;
                    if ($prevBhuktiEnd !== null && is_string($bStart) && $bStart !== '' && $prevBhuktiEnd !== $bStart) {
                        $warnings[] = "Bhukti timeline boundary mismatch in {$mdLabel} between {$prevBhuktiLabel} end and {$bhuktiLabel} start.";
                    }
                    $prevBhuktiEnd = (is_string($bEnd) && $bEnd !== '') ? $bEnd : null;
                    $prevBhuktiLabel = $bhuktiLabel;
                }

                if ($bhuktis !== []) {
                    $firstStart = $bhuktis[0]['start'] ?? null;
                    $lastEnd = $bhuktis[count($bhuktis) - 1]['end'] ?? null;
                    if (is_string($start) && $start !== '' && is_string($firstStart) && $firstStart !== '' && $firstStart !== $start) {
                        $warnings[] = "{$mdLabel}: first Bhukti start does not match Mahadasha start.";
                    }
                    if (is_string($end) && $end !== '' && is_string($lastEnd) && $lastEnd !== '' && $lastEnd !== $end) {
                        $warnings[] = "{$mdLabel}: last Bhukti end does not match Mahadasha end.";
                    }
                }
            }

            $prevEnd = (is_string($end) && $end !== '') ? $end : null;
            $prevLabel = $mdLabel;
        }

        return array_values(array_unique($warnings));
    }

    private function timelineDatesComplete(array $mahadashas, bool $timelineFetched): bool
    {
        if (!$timelineFetched || $mahadashas === []) {
            return false;
        }

        foreach ($mahadashas as $md) {
            if ($this->effectiveDateIssues($md) !== [] || empty($md['start']) || empty($md['end'])) {
                return false;
            }
            if (!empty($md['bhuktis_loaded'])) {
                $bhuktis = is_array($md['bhuktis'] ?? null) ? array_values(array_filter($md['bhuktis'], 'is_array')) : [];
                if ($bhuktis === []) {
                    return false;
                }
                foreach ($bhuktis as $bhukti) {
                    if ($this->effectiveDateIssues($bhukti) !== [] || empty($bhukti['start']) || empty($bhukti['end'])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Uses a previously validated horoscope context (no external API calls).
     *
     * @throws ValidationException
     */
    public function questionRecommendation(array $context, string $questionCode): array
    {
        $lagnaCode = (string) ($context['lagna_code'] ?? '');
        $planetHouses = is_array($context['planet_houses'] ?? null) ? $context['planet_houses'] : [];

        $questionContext = $this->recommendationService->questionContext($lagnaCode, $questionCode);
        $lordPlanet = $questionContext['lord_planet'];
        $lordHouse = $planetHouses[$lordPlanet] ?? null;

        if (!is_int($lordHouse) || $lordHouse < 1 || $lordHouse > 12) {
            throw ValidationException::withMessages([
                'question_code' => ["The natal house for the ruling planet ({$questionContext['lord_planet_label']}) is unavailable in the calculated horoscope."],
            ]);
        }

        $result = $this->recommendationService->recommendQuestionBased([
            'lagna_code' => $lagnaCode,
            'question_code' => $questionCode,
            'lord_house' => $lordHouse,
        ]);

        $result['question_context'] = $questionContext + [
            'lord_house' => $lordHouse,
            'lord_house_source' => 'calculated_horoscope',
        ];

        return $result;
    }

    public function recommendationForPeriod(string $lagnaCode, string $dashaLord, string $bhuktiLord, array $planetHouses): array
    {
        $dashaLord = $this->normalizePlanetName($dashaLord);
        $bhuktiLord = $this->normalizePlanetName($bhuktiLord);
        if ($dashaLord === null || $bhuktiLord === null) {
            throw ValidationException::withMessages(['period' => ['Invalid Dasha or Bhukti planet.']]);
        }
        $dashaHouse = $planetHouses[$dashaLord] ?? null;
        $bhuktiHouse = $planetHouses[$bhuktiLord] ?? null;
        if (!is_int($dashaHouse) || !is_int($bhuktiHouse)) {
            throw ValidationException::withMessages(['period' => ['Natal house for selected period planet is unavailable.']]);
        }
        return $this->recommendationService->recommendDashaBhukti([
            'lagna_code' => $lagnaCode,
            'dasha_lord' => $dashaLord,
            'dasha_house' => $dashaHouse,
            'bhukti_lord' => $bhuktiLord,
            'bhukti_house' => $bhuktiHouse,
        ]);
    }

    public function buildBirthPayload(array $input): array
    {
        return $this->astrologyApiService->buildBirthPayload($input);
    }

    public function businessDate(): string
    {
        return CarbonImmutable::now((string) config('services.business_timezone', 'Asia/Kolkata'))->toDateString();
    }

    private function ascendantSignFromPlanets(array $planetRows): ?string
    {
        foreach ($planetRows as $row) {
            if (strtolower(trim((string) ($row['name'] ?? ''))) === 'ascendant') {
                return $this->firstNonEmpty([$row['sign'] ?? null]);
            }
        }

        return null;
    }

    private function resolveLagnaCode(string $signName, array $supportedCodes): string
    {
        $key = strtolower(trim($signName));
        $mapped = config('prediction.name_mappings.workbook_lagnams.'.$key);

        if (is_string($mapped) && $mapped !== '') {
            $code = strtolower($mapped);
            $code = self::WRITING_SYSTEM_LAGNA_OVERRIDES[$code] ?? $code;

            if (in_array($code, $supportedCodes, true)) {
                return $code;
            }
        }

        if (in_array($key, $supportedCodes, true)) {
            return $key;
        }

        throw ValidationException::withMessages([
            'horoscope' => ["Unable to map Ascendant '{$signName}' to a supported Lagnam code."],
        ]);
    }

    private function normalizePlanetaryPositions(array $planetRows, string $ascendantSign): array
    {
        $ascIndex = array_search(strtolower(trim($ascendantSign)), self::SIGN_ORDER, true);
        $positions = [];

        foreach (self::REQUIRED_PLANETS as $planet) {
            $row = null;
            foreach ($planetRows as $candidate) {
                if (strtolower(trim((string) ($candidate['name'] ?? ''))) === $planet) {
                    $row = $candidate;
                    break;
                }
            }

            if (!is_array($row)) {
                throw ValidationException::withMessages([
                    'horoscope' => ["Natal position for planet '".ucfirst($planet)."' was missing from the AstrologyAPI response."],
                ]);
            }

            $house = $row['house'] ?? null;
            $sign = trim((string) ($row['sign'] ?? ''));
            $signIndex = array_search(strtolower($sign), self::SIGN_ORDER, true);

            if (!is_numeric($house) || (int) $house < 1 || (int) $house > 12 || $signIndex === false) {
                throw ValidationException::withMessages([
                    'horoscope' => ["Invalid natal sign or house for '".ucfirst($planet)."' in the AstrologyAPI response."],
                ]);
            }

            $house = (int) $house;
            $lagnaRelativeHouse = (($signIndex - $ascIndex + 12) % 12) + 1;

            if ($house !== $lagnaRelativeHouse) {
                throw ValidationException::withMessages([
                    'horoscope' => ["Natal house {$house} for '".ucfirst($planet)."' is inconsistent with the Lagna-relative Rasi chart (expected house {$lagnaRelativeHouse})."],
                ]);
            }

            $positions[] = [
                'planet' => $planet,
                'label' => ucfirst($planet),
                'sign' => $sign,
                'sign_number' => $signIndex + 1,
                'house' => $house,
                'degree' => isset($row['normDegree']) && is_numeric($row['normDegree']) ? round((float) $row['normDegree'], 2) : null,
                'full_degree' => isset($row['fullDegree']) && is_numeric($row['fullDegree']) ? round((float) $row['fullDegree'], 4) : null,
                'is_retro' => filter_var($row['isRetro'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $positions;
    }

    private function buildPeriod(string $type, string $lord, int $house, mixed $rawPeriod, string $calculationDate): array
    {
        if (!is_array($rawPeriod)) {
            throw ValidationException::withMessages([
                'horoscope' => ["{$type} period details were missing from the AstrologyAPI response."],
            ]);
        }

        [$start, $startIssue] = $this->parseProviderDateField($rawPeriod['start'] ?? null);
        [$end, $endIssue] = $this->parseProviderDateField($rawPeriod['end'] ?? null);
        $issues = [];
        if ($startIssue !== null) {
            $issues[] = 'start_'.$startIssue;
        }
        if ($endIssue !== null) {
            $issues[] = 'end_'.$endIssue;
        }
        if ($issues === [] && $start !== null && $end !== null && $end->lt($start)) {
            $issues[] = 'end_before_start';
        }

        if ($start !== null && $end !== null) {
            $calc = CarbonImmutable::parse($calculationDate, $this->businessTimezone())->startOfDay();
            if ($end->lt($start) || $calc->lt($start->startOfDay()->subDay()) || $calc->gt($end->startOfDay()->addDay())) {
                throw ValidationException::withMessages([
                    'horoscope' => ["{$type} period from AstrologyAPI ({$start->toDateString()} to {$end->toDateString()}) does not cover calculation date {$calculationDate}."],
                ]);
            }
        }

        return [
            'type' => $type,
            'lord' => $lord,
            'lord_label' => ucfirst($lord),
            'house' => $house,
            'start' => $start?->format('Y-m-d H:i'),
            'end' => $end?->format('Y-m-d H:i'),
            'start_date' => $start?->toDateString(),
            'end_date' => $end?->toDateString(),
            'date_issues' => $issues,
        ];
    }

    private function parseProviderTimestamp(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $normalized = preg_replace('/\s+/', ' ', trim($value));
        if (!is_string($normalized) || !preg_match(self::PROVIDER_TIMESTAMP_PATTERN, $normalized, $matches)) {
            return null;
        }

        $day = (int) $matches[1];
        $month = (int) $matches[2];
        $year = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59) {
            return null;
        }

        $canonical = sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute);

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $canonical, $this->businessTimezone());
        } catch (Throwable) {
            return null;
        }

        if (!$parsed instanceof CarbonImmutable || $parsed->format('Y-m-d H:i:s') !== $canonical) {
            return null;
        }

        return $parsed;
    }

    private function businessTimezone(): string
    {
        return (string) config('services.business_timezone', 'Asia/Kolkata');
    }

    private function normalizePlanetName(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $key = strtolower(trim($value));
        $canonical = config('prediction.name_mappings.planets.'.$key);
        $code = is_string($canonical) && $canonical !== '' ? strtolower($canonical) : $key;

        return in_array($code, RagaRecommendationService::PLANETS, true) ? $code : null;
    }

    private function firstNonEmpty(array $values): mixed
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
