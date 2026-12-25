<?php

namespace Tests\Unit;

use App\Services\RagaHoroscopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/RagaRecommendationServiceTest.php';

class RagaHoroscopeServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Http::preventStrayRequests(false);
        DB::clearResolvedInstance('db');
        parent::tearDown();
    }

    private function validBirthInput(): array
    {
        return [
            'date_of_birth' => '1980-03-11',
            'time_of_birth' => '08:20',
            'timezone' => 'America/New_York',
            'latitude' => 40.7128,
            'longitude' => -74.0060,
            'place_of_birth' => 'New York',
            'country' => 'United States',
            'country_code' => 'US',
        ];
    }

    private function fixtureDatabase(): RagaRecommendationFakeDb
    {
        $codes = ['mesham', 'rishabam', 'mithunam', 'kadagam', 'simmam', 'kanni',
            'thulam', 'viruchigam', 'dhanusu', 'magaram', 'kumbam', 'meenam'];

        return new RagaRecommendationFakeDb([
            'music_rasis' => array_map(fn ($code, $i) => (object) [
                'id' => $i + 1,
                'rasi_code' => $code,
                'rasi_name_en' => ucfirst($code),
                'rasi_name_ta' => '$'.$code,
                'zodiac_symbol' => (string) ($i + 1),
                'display_order' => $i + 1,
            ], $codes, array_keys($codes)),
            'music_dasha_bhukti_rules' => [
                (object) [
                    'id' => 35763,
                    'lagna_code' => 'mesham',
                    'dasha_lord' => 'mars',
                    'dasha_house' => 4,
                    'bhukti_lord' => 'saturn',
                    'bhukti_house' => 9,
                    'raga_1_number' => 15,
                    'raga_2_number' => 20,
                    'raga_3_number' => 15,
                    'source_serial' => 393,
                ],
            ],
            'music_question_master' => [
                (object) [
                    'question_code' => 'Q1',
                    'display_order' => 1,
                    'category' => 'Personal',
                    'question_ta' => 'à®Žà®©à®•à¯à®•à¯ à®Žà®ªà¯à®ªà¯‹à®¤à¯ à®¤à®¿à®°à¯à®®à®£à®®à¯ à®¨à®Ÿà®•à¯à®•à¯à®®à¯?',
                    'related_house' => 7,
                ],
            ],
            'music_question_raga_rules' => [
                (object) [
                    'id' => 4818,
                    'lagna_code' => 'mesham',
                    'question_code' => 'Q1',
                    'lord_planet' => 'venus',
                    'lord_house' => 4,
                    'raga_1_number' => 28,
                    'raga_2_number' => 22,
                    'raga_3_number' => 27,
                    'source_excel_row' => 5,
                ],
            ],
            'music_melakarta_ragas' => [
                (object) ['raga_number' => 15, 'raga_name_ta' => 'à®®à®¾à®¯à®¾à®®à®¾à®³à®µà®•à¯Œà®³à¯ˆ'],
                (object) ['raga_number' => 20, 'raga_name_ta' => 'à®®à®¾à®²à®µà®¸à¯à®°à¯€'],
                (object) ['raga_number' => 28, 'raga_name_ta' => 'à®¹à®°à®¿à®•à®¾à®®à¯à®ªà¯‹à®œà®¿'],
                (object) ['raga_number' => 22, 'raga_name_ta' => 'à®•à®°à®¹à®°à®ªà¯à®°à®¿à®¯à®¾'],
                (object) ['raga_number' => 27, 'raga_name_ta' => 'à®šà®°à®™à¯à®•à®¿'],
            ],
        ]);
    }

    /**
     * Mirrors the actual AstrologyAPI response fields observed in saved reports and cached payloads:
     * astro_details.ascendant, planets[].{name,sign,house,normDegree,fullDegree,isRetro},
     * current_vdasha.{major,minor}.{planet,start,end}.
     */
    private function mockAstrologyResponses(string $ascendant = 'Aries', array $overrides = []): void
    {
        $baseUrl = rtrim((string) config('services.astrology.base_url'), '/');
        $signs = ['Aries', 'Taurus', 'Gemini', 'Cancer', 'Leo', 'Virgo',
            'Libra', 'Scorpio', 'Sagittarius', 'Capricorn', 'Aquarius', 'Pisces'];
        $ascIndex = array_search($ascendant, $signs, true);

        $bySign = [
            'Sun' => 'Aquarius', 'Moon' => 'Sagittarius', 'Mars' => 'Cancer',
            'Mercury' => 'Leo', 'Jupiter' => 'Leo', 'Venus' => 'Cancer',
            'Saturn' => 'Sagittarius', 'Rahu' => 'Virgo', 'Ketu' => 'Pisces',
        ];
        $planets = [];
        foreach ($bySign as $name => $sign) {
            $signIndex = array_search($sign, $signs, true);
            $planets[] = [
                'id' => count($planets),
                'name' => $name,
                'sign' => $sign,
                'signLord' => 'Mars',
                'house' => (($signIndex - $ascIndex + 12) % 12) + 1,
                'normDegree' => 12.34,
                'fullDegree' => 72.34,
                'isRetro' => 'false',
            ];
        }

        $dasha = [
            'major' => ['planet' => 'Mars', 'planet_id' => 2, 'start' => '10-2-2019  6:39', 'end' => '10-2-2039  6:39'],
            'minor' => ['planet' => 'Saturn', 'planet_id' => 6, 'start' => '11-4-2026  21:39', 'end' => '11-4-2029  15:39'],
            'sub_minor' => ['planet' => 'Jupiter', 'planet_id' => 4, 'start' => '23-9-2026  6:21', 'end' => '16-2-2027  8:45'],
        ];
        $major = [
            ['planet' => 'Mars', 'start' => '10-2-2019  6:39', 'end' => '10-2-2026  6:39'],
            ['planet' => 'Rahu', 'start' => '10-2-2026  6:39', 'end' => '10-2-2044  6:39'],
            ['planet' => 'Jupiter', 'start' => '10-2-2044  6:39', 'end' => '10-2-2060  6:39'],
        ];
        $subMars = [
            ['planet' => 'Mars', 'start' => '10-2-2019  6:39', 'end' => '7-7-2019  18:0'],
            ['planet' => 'Saturn', 'start' => '11-4-2026  21:39', 'end' => '20-5-2027  0:0'],
        ];

        $responses = [
            'astro_details' => ['ascendant' => $ascendant, 'ascendant_lord' => 'Mars'],
            'planets' => array_merge([['name' => 'Ascendant', 'sign' => $ascendant, 'house' => 1]], $planets),
            'current_vdasha' => $dasha,
            'major_vdasha' => $major,
            'sub_vdasha' => $subMars,
        ];
        $responses = array_replace_recursive($responses, $overrides);

        Http::fake([
            $baseUrl.'/astro_details' => Http::response($responses['astro_details'], 200),
            $baseUrl.'/planets' => Http::response($responses['planets'], 200),
            $baseUrl.'/current_vdasha' => Http::response($responses['current_vdasha'], 200),
            $baseUrl.'/major_vdasha' => Http::response($responses['major_vdasha'], 200),
            $baseUrl.'/sub_vdasha/*' => Http::response($responses['sub_vdasha'], 200),
        ]);
    }

    public function test_calculate_maps_actual_astrology_fields_and_matches_manual_dasha_result(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses();

        $data = app(RagaHoroscopeService::class)->calculate($this->validBirthInput());

        $this->assertSame('mesham', $data['lagna']['code']);
        $this->assertSame('Aries', $data['lagna']['sign']);
        $this->assertCount(9, $data['planetary_positions']);
        $this->assertSame(4, $data['planet_houses']['mars']);
        $this->assertSame(9, $data['planet_houses']['saturn']);
        $this->assertSame('mars', $data['current_dasha']['lord']);
        $this->assertSame(4, $data['current_dasha']['house']);
        $this->assertSame('saturn', $data['current_bhukti']['lord']);
        $this->assertSame(9, $data['current_bhukti']['house']);
        $this->assertSame('2019-02-10 06:39', $data['current_dasha']['start']);
        $this->assertSame('2029-04-11 15:39', $data['current_bhukti']['end']);
        $this->assertSame(5, $data['api_call_count']);
        $this->assertTrue($data['dasha_bhukti_availability']['available']);
        $this->assertTrue($data['dasha_bhukti_recommendation']['found']);
        $this->assertSame([15, 20, 15], array_column($data['dasha_bhukti_recommendation']['recommendations'], 'raga_number'));
        $this->assertSame(393, $data['dasha_bhukti_recommendation']['matched_rule']['source_serial']);
        Http::assertSentCount(5);

        // Equivalent manual selection returns the identical recommendation.
        $manual = app(RagaHoroscopeService::class);
        $this->assertSame(
            [15, 20, 15],
            array_column(app(\App\Services\RagaRecommendationService::class)->recommendDashaBhukti([
                'lagna_code' => 'mesham',
                'dasha_lord' => 'mars',
                'dasha_house' => 4,
                'bhukti_lord' => 'saturn',
                'bhukti_house' => 9,
            ])['recommendations'], 'raga_number')
        );
        $this->assertNotNull($manual);
    }

    public function test_question_recommendation_uses_derived_house_with_no_extra_api_calls(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses();

        $service = app(RagaHoroscopeService::class);
        $data = $service->calculate($this->validBirthInput());
        $context = [
            'lagna_code' => $data['lagna']['code'],
            'planet_houses' => $data['planet_houses'],
        ];

        $result = $service->questionRecommendation($context, 'Q1');

        $this->assertTrue($result['found']);
        $this->assertSame([28, 22, 27], array_column($result['recommendations'], 'raga_number'));
        $this->assertSame(7, $result['question_context']['related_house']);
        $this->assertSame('venus', $result['question_context']['lord_planet']);
        $this->assertSame(4, $result['input']['lord_house']);
        $this->assertSame('calculated_horoscope', $result['question_context']['lord_house_source']);
        Http::assertSentCount(5);
    }

    public function test_all_twelve_lagnas_are_supported_for_question_recommendations(): void
    {
        $codes = ['mesham', 'rishabam', 'mithunam', 'kadagam', 'simmam', 'kanni',
            'thulam', 'viruchigam', 'dhanusu', 'magaram', 'kumbam', 'meenam'];
        $rules = array_map(fn ($code) => (object) [
            'id' => 5000,
            'lagna_code' => $code,
            'question_code' => 'Q1',
            'lord_planet' => 'venus',
            'lord_house' => 4,
            'raga_1_number' => 28,
            'raga_2_number' => 22,
            'raga_3_number' => 27,
            'source_excel_row' => 5,
        ], $codes);

        $db = $this->fixtureDatabase();
        $reflection = new \ReflectionProperty($db, 'tables');
        $tables = $reflection->getValue($db);
        $tables['music_question_raga_rules'] = $rules;
        $reflection->setValue($db, $tables);
        DB::swap($db);
        $this->mockAstrologyResponses();

        $service = app(RagaHoroscopeService::class);
        $data = $service->calculate($this->validBirthInput());
        $houses = $data['planet_houses'];

        foreach ($codes as $code) {
            $result = $service->questionRecommendation([
                'lagna_code' => $code,
                'planet_houses' => $houses,
            ], 'Q1');
            $this->assertTrue($result['found'], "Expected Q1 rule for {$code}");
            $this->assertSame([28, 22, 27], array_column($result['recommendations'], 'raga_number'));
        }
        Http::assertSentCount(5);
    }

    public function test_other_lagna_returns_horoscope_without_mesham_fallback(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses('Taurus');

        $data = app(RagaHoroscopeService::class)->calculate($this->validBirthInput());

        $this->assertSame('rishabam', $data['lagna']['code']);
        $this->assertCount(9, $data['planetary_positions']);
        $this->assertFalse($data['dasha_bhukti_availability']['available']);
        $this->assertNull($data['dasha_bhukti_recommendation']);
        $this->assertSame('Recommendation data for this Lagnam is not yet available.', $data['dasha_bhukti_message']);
        Http::assertSentCount(5);
    }

    public function test_inconsistent_planet_house_is_rejected(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses('Aries', [
            'planets' => [[
                'name' => 'Mars', 'sign' => 'Cancer', 'house' => 5,
                'normDegree' => 12.34, 'isRetro' => 'false',
            ]],
        ]);

        try {
            app(RagaHoroscopeService::class)->calculate($this->validBirthInput());
            $this->fail('Expected inconsistent natal house to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Lagna-relative Rasi chart', (string) collect($e->errors())->flatten()->first());
        }
    }

    public function test_missing_dasha_is_reported(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses('Aries', ['current_vdasha' => ['minor' => null]]);

        try {
            app(RagaHoroscopeService::class)->calculate($this->validBirthInput());
            $this->fail('Expected missing Bhukti lord to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Bhukti lord was missing', (string) collect($e->errors())->flatten()->first());
        }
    }

    public function test_stale_dasha_period_is_reported(): void
    {
        DB::swap($this->fixtureDatabase());
        $this->mockAstrologyResponses('Aries', [
            'current_vdasha' => ['minor' => ['planet' => 'Saturn', 'start' => '1-1-2020  0:00', 'end' => '1-1-2021  0:00']],
        ]);

        try {
            app(RagaHoroscopeService::class)->calculate($this->validBirthInput());
            $this->fail('Expected stale period to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('does not cover calculation date', (string) collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Sanitized actual provider timestamps for the affected Rahu Mahadasha horoscope
     * (non-padded month/day/hour/minute, e.g. "5-1-1970  9:5", "7-7-2030  0:5").
     */
    private function actualProviderFixtures(): array
    {
        return [
            'current' => [
                'major' => ['planet' => 'Rahu', 'planet_id' => 7, 'start' => '5-1-2020  21:5', 'end' => '5-1-2038  9:5'],
                'minor' => ['planet' => 'Saturn', 'planet_id' => 6, 'start' => '10-2-2025  15:41', 'end' => '18-12-2027  14:47'],
            ],
            'major' => [
                ['planet' => 'Ketu', 'start' => '5-1-1970  9:5', 'end' => '5-1-1977  3:5'],
                ['planet' => 'Venus', 'start' => '5-1-1977  3:5', 'end' => '5-1-1997  3:5'],
                ['planet' => 'Sun', 'start' => '5-1-1997  3:5', 'end' => '5-1-2003  15:5'],
                ['planet' => 'Moon', 'start' => '5-1-2003  15:5', 'end' => '5-1-2013  3:5'],
                ['planet' => 'Mars', 'start' => '5-1-2013  3:5', 'end' => '5-1-2020  21:5'],
                ['planet' => 'Rahu', 'start' => '5-1-2020  21:5', 'end' => '5-1-2038  9:5'],
                ['planet' => 'Jupiter', 'start' => '5-1-2038  9:5', 'end' => '5-1-2054  9:5'],
                ['planet' => 'Saturn', 'start' => '5-1-2054  9:5', 'end' => '5-1-2073  3:5'],
                ['planet' => 'Mercury', 'start' => '5-1-2073  3:5', 'end' => '5-1-2090  9:5'],
            ],
            'rahu_bhuktis' => [
                ['planet' => 'Rahu', 'start' => '5-1-2020  21:5', 'end' => '18-9-2022  1:17'],
                ['planet' => 'Jupiter', 'start' => '18-9-2022  1:17', 'end' => '10-2-2025  15:41'],
                ['planet' => 'Saturn', 'start' => '10-2-2025  15:41', 'end' => '18-12-2027  14:47'],
                ['planet' => 'Mercury', 'start' => '18-12-2027  14:47', 'end' => '7-7-2030  0:5'],
                ['planet' => 'Ketu', 'start' => '7-7-2030  0:5', 'end' => '25-7-2031  12:23'],
                ['planet' => 'Venus', 'start' => '25-7-2031  12:23', 'end' => '25-7-2034  6:23'],
                ['planet' => 'Sun', 'start' => '25-7-2034  6:23', 'end' => '18-6-2035  23:47'],
                ['planet' => 'Moon', 'start' => '18-6-2035  23:47', 'end' => '17-12-2036  20:47'],
                ['planet' => 'Mars', 'start' => '17-12-2036  20:47', 'end' => '5-1-2038  9:5'],
            ],
        ];
    }

    public function test_actual_provider_non_padded_timestamps_normalize_for_mahadasha_and_bhukti(): void
    {
        DB::swap($this->fixtureDatabase());
        $fixtures = $this->actualProviderFixtures();
        $this->mockAstrologyResponses('Aries', [
            'current_vdasha' => $fixtures['current'],
            'major_vdasha' => $fixtures['major'],
            'sub_vdasha' => $fixtures['rahu_bhuktis'],
        ]);

        $data = app(RagaHoroscopeService::class)->calculate($this->validBirthInput());
        $timeline = $data['timeline'];
        $mds = collect($timeline['mahadashas'])->keyBy('lord');

        $this->assertTrue($timeline['timeline_fetched']);
        $this->assertTrue($timeline['dates_complete']);
        $this->assertSame('COMPLETE', $timeline['dates_status']);
        $this->assertSame([], $timeline['warnings']);
        $this->assertCount(9, $timeline['mahadashas']);
        $this->assertSame(5, $data['api_call_count']);

        // All nine Mahadasha dates normalized from non-padded provider values.
        $expectedMahadashas = [
            'ketu' => ['1970-01-05 09:05', '1977-01-05 03:05'],
            'venus' => ['1977-01-05 03:05', '1997-01-05 03:05'],
            'sun' => ['1997-01-05 03:05', '2003-01-05 15:05'],
            'moon' => ['2003-01-05 15:05', '2013-01-05 03:05'],
            'mars' => ['2013-01-05 03:05', '2020-01-05 21:05'],
            'rahu' => ['2020-01-05 21:05', '2038-01-05 09:05'],
            'jupiter' => ['2038-01-05 09:05', '2054-01-05 09:05'],
            'saturn' => ['2054-01-05 09:05', '2073-01-05 03:05'],
            'mercury' => ['2073-01-05 03:05', '2090-01-05 09:05'],
        ];
        foreach ($expectedMahadashas as $lord => [$start, $end]) {
            $this->assertSame($start, $mds[$lord]['start'], "Mahadasha {$lord} start");
            $this->assertSame($end, $mds[$lord]['end'], "Mahadasha {$lord} end");
            $this->assertSame([], $mds[$lord]['date_issues']);
        }
        $this->assertSame('current', $mds['rahu']['status']);
        $this->assertSame('past', $mds['mars']['status']);
        $this->assertSame('upcoming', $mds['jupiter']['status']);

        // Current periods normalized from the same provider format.
        $this->assertSame('2020-01-05 21:05', $data['current_dasha']['start']);
        $this->assertSame('2038-01-05 09:05', $data['current_dasha']['end']);
        $this->assertSame('2025-02-10 15:41', $data['current_bhukti']['start']);
        $this->assertSame('2027-12-18 14:47', $data['current_bhukti']['end']);
        $this->assertSame([], $data['current_dasha']['date_issues']);
        $this->assertSame([], $data['current_bhukti']['date_issues']);

        // All nine Rahu Bhukti dates normalized, including ":5" minute boundaries.
        $bhuktis = collect($mds['rahu']['bhuktis'])->keyBy('lord');
        $expectedBhuktis = [
            'rahu' => ['2020-01-05 21:05', '2022-09-18 01:17'],
            'jupiter' => ['2022-09-18 01:17', '2025-02-10 15:41'],
            'saturn' => ['2025-02-10 15:41', '2027-12-18 14:47'],
            'mercury' => ['2027-12-18 14:47', '2030-07-07 00:05'],
            'ketu' => ['2030-07-07 00:05', '2031-07-25 12:23'],
            'venus' => ['2031-07-25 12:23', '2034-07-25 06:23'],
            'sun' => ['2034-07-25 06:23', '2035-06-18 23:47'],
            'moon' => ['2035-06-18 23:47', '2036-12-17 20:47'],
            'mars' => ['2036-12-17 20:47', '2038-01-05 09:05'],
        ];
        $this->assertCount(9, $bhuktis);
        foreach ($expectedBhuktis as $lord => [$start, $end]) {
            $this->assertSame($start, $bhuktis[$lord]['start'], "Rahu bhukti {$lord} start");
            $this->assertSame($end, $bhuktis[$lord]['end'], "Rahu bhukti {$lord} end");
            $this->assertSame([], $bhuktis[$lord]['date_issues']);
        }
        $refreshed = app(RagaHoroscopeService::class)->refreshTimelineStatuses($timeline, '2026-12-22');
        $this->assertSame('rahu', $refreshed['current_mahadasha_lord_as_of']);
        $this->assertSame('saturn', $refreshed['current_antardasha_lord_as_of']);
        $refreshedMds = collect($refreshed['mahadashas'])->keyBy('lord');
        $this->assertSame('current', $refreshedMds['rahu']['status']);
        $this->assertSame('past', $refreshedMds['mars']['status']);
        $this->assertSame('upcoming', $refreshedMds['jupiter']['status']);
        $refreshedBhuktis = collect($refreshedMds['rahu']['bhuktis'])->keyBy('lord');
        $this->assertSame('current', $refreshedBhuktis['saturn']['status']);
        Http::assertSentCount(5);
    }

    public function test_current_mahadasha_and_bhukti_dates_are_populated_from_validated_timeline_periods(): void
    {
        DB::swap($this->fixtureDatabase());
        $fixtures = $this->actualProviderFixtures();
        $fixtures['current']['major']['start'] = null;
        $fixtures['current']['major']['end'] = null;
        $fixtures['current']['minor']['start'] = null;
        $fixtures['current']['minor']['end'] = null;
        $this->mockAstrologyResponses('Aries', [
            'current_vdasha' => $fixtures['current'],
            'major_vdasha' => $fixtures['major'],
            'sub_vdasha' => $fixtures['rahu_bhuktis'],
        ]);

        $data = app(RagaHoroscopeService::class)->calculate($this->validBirthInput());

        $this->assertSame('2020-01-05 21:05', $data['current_dasha']['start']);
        $this->assertSame('2038-01-05 09:05', $data['current_dasha']['end']);
        $this->assertSame('2025-02-10 15:41', $data['current_bhukti']['start']);
        $this->assertSame('2027-12-18 14:47', $data['current_bhukti']['end']);
        $this->assertSame([], $data['current_dasha']['date_issues']);
        $this->assertSame([], $data['current_bhukti']['date_issues']);
        Http::assertSentCount(5);
    }

    public function test_invalid_missing_and_ambiguous_provider_dates_produce_warnings_without_fabricating_dates(): void
    {
        DB::swap($this->fixtureDatabase());
        $fixtures = $this->actualProviderFixtures();
        $major = $fixtures['major'];
        $major[0]['start'] = 'not-a-date';
        $major[1]['end'] = null;
        $major[2]['end'] = '1997-01-05 15:05'; // ISO is not a verified provider format
        $this->mockAstrologyResponses('Aries', [
            'current_vdasha' => $fixtures['current'],
            'major_vdasha' => $major,
            'sub_vdasha' => $fixtures['rahu_bhuktis'],
        ]);

        $data = app(RagaHoroscopeService::class)->calculate($this->validBirthInput());
        $timeline = $data['timeline'];
        $mds = collect($timeline['mahadashas'])->keyBy('lord');

        $this->assertTrue($timeline['timeline_fetched']);
        $this->assertFalse($timeline['dates_complete']);
        $this->assertSame('INCOMPLETE', $timeline['dates_status']);
        $this->assertSame([], $timeline['errors']);
        $this->assertNull($mds['ketu']['start']);
        $this->assertSame('1977-01-05 03:05', $mds['ketu']['end']);
        $this->assertContains('start_invalid', $mds['ketu']['date_issues']);
        $this->assertNull($mds['venus']['end']);
        $this->assertContains('end_missing', $mds['venus']['date_issues']);
        $this->assertNull($mds['sun']['end']);
        $this->assertContains('end_invalid', $mds['sun']['date_issues']);

        // Single-boundary status: only Past/Upcoming when that boundary is sufficient.
        $refreshed = app(RagaHoroscopeService::class)->refreshTimelineStatuses($timeline, '2026-12-22');
        $refreshedMds = collect($refreshed['mahadashas'])->keyBy('lord');
        $this->assertSame('past', $refreshedMds['ketu']['status']);       // end-only and as-of is after end
        $this->assertSame('unknown', $refreshedMds['venus']['status']);    // start-only and as-of is after start
        $this->assertSame('unknown', $refreshedMds['sun']['status']);      // start-only and as-of is after start

        $warnings = implode(' ', $timeline['warnings']);
        $this->assertStringContainsString('Mahadasha Ketu: start date uses an invalid or unsupported provider format.', $warnings);
        $this->assertStringContainsString('Mahadasha Venus: end date is missing from the provider response.', $warnings);
        $this->assertStringContainsString('Mahadasha Sun: end date uses an invalid or unsupported provider format.', $warnings);
        Http::assertSentCount(5);
    }

    public function test_timeline_status_uses_single_boundary_only_when_sufficient_and_warns_on_inconsistent_ranges(): void
    {
        $service = app(RagaHoroscopeService::class);
        $md = fn (string $lord, ?string $start, ?string $end, array $issues = []) => [
            'lord' => $lord,
            'lord_label' => ucfirst($lord),
            'start' => $start,
            'end' => $end,
            'start_date' => $start ? substr($start, 0, 10) : null,
            'end_date' => $end ? substr($end, 0, 10) : null,
            'date_issues' => $issues,
            'bhuktis' => [],
            'bhuktis_loaded' => false,
        ];

        $timeline = [
            'timeline_fetched' => true,
            'mahadashas' => [
                $md('sun', null, '2026-01-01 00:00', ['start_missing']),
                $md('moon', null, '2027-01-01 00:00', ['start_missing']),
                $md('mars', '2027-01-01 00:00', null, ['end_missing']),
                $md('mercury', '2026-01-01 00:00', null, ['end_missing']),
                $md('jupiter', '2025-01-01 00:00', '2027-01-01 00:00'),
                $md('venus', '2027-01-01 00:00', '2028-01-01 00:00'),
                $md('rahu', '2024-01-01 00:00', '2025-01-01 00:00'),
                $md('ketu', '2027-02-01 00:00', '2026-01-01 00:00', ['end_before_start']),
            ],
        ];

        $refreshed = $service->refreshTimelineStatuses($timeline, '2026-06-01');
        $statuses = array_column($refreshed['mahadashas'], 'status', 'lord');

        $this->assertSame('past', $statuses['sun']);
        $this->assertSame('unknown', $statuses['moon']);
        $this->assertSame('upcoming', $statuses['mars']);
        $this->assertSame('unknown', $statuses['mercury']);
        $this->assertSame('current', $statuses['jupiter']);
        $this->assertSame('upcoming', $statuses['venus']);
        $this->assertSame('past', $statuses['rahu']);
        $this->assertSame('unknown', $statuses['ketu']);
        $this->assertFalse($refreshed['dates_complete']);
        $this->assertSame('INCOMPLETE', $refreshed['dates_status']);
        $this->assertStringContainsString('Mahadasha Ketu: end date is earlier than start date.', implode(' ', $refreshed['warnings']));
    }
}
