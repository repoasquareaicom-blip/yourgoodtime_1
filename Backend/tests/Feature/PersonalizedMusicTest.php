<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PersonalizedMusicTest extends TestCase
{
    private const ROOT = '/api/music/personalized/';

    private const BIRTH = [
        'date_of_birth' => '1975-02-07', 'time_of_birth' => '12:30',
        'place_of_birth' => 'Chennai', 'latitude' => 13, 'longitude' => 80,
        'timezone' => 'Asia/Kolkata',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'services.astrology.access_token' => 'test',
            'services.astrology.base_url' => 'https://provider.test']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        foreach ([
            'users' => 'created_at',
            'website_traffic_stats' => 'visit_date,visit_hour,visit_minute,page_name,device_category,page_views',
            'music_rasis' => 'rasi_code,rasi_name_en,rasi_name_ta,zodiac_symbol,display_order',
            'music_question_master' => 'question_code,display_order,category,question_ta,related_house',
            'music_dasha_bhukti_rules' => 'lagna_code,dasha_lord,dasha_house,bhukti_lord,bhukti_house,raga_1_number,raga_2_number,raga_3_number,source_serial',
            'music_question_raga_rules' => 'lagna_code,question_code,lord_planet,lord_house,raga_1_number,raga_2_number,raga_3_number,source_excel_row',
            'music_melakarta_ragas' => 'raga_number,raga_name_ta',
            'music_melakarta_raga_details' => 'raga_number,raga_name_en',
            'music_melakarta_videos' => 'youtube_video_id,title,movie_name,composer,embed_status,status',
            'music_melakarta_raga_videos' => 'raga_number,category,youtube_video_id,display_title,status,review_status,display_order,source_references',
            'music_raga_calculation_history' => 'admin_user_id,access_source,calculated_at,calculation_timezone,date_of_birth,time_of_birth,birth_timezone,place_of_birth,country,country_code,latitude,longitude,lagna_code,lagna_name_en,lagna_name_ta,lagna_sign,planetary_positions_json,planet_houses_json,dasha_at_calculation_json,bhukti_at_calculation_json,timeline_json,dasha_bhukti_recommendation_json,api_call_count,source,created_at,updated_at',
            'music_raga_recommendation_history' => 'request_id,actor_type,actor_id,horoscope_history_id,input_mode,action_type,lagna_code,question_code,input_json,result_json,matched_rule_id,status,error_code,error_message,http_status,api_call_count,response_time_ms,created_at,access_source',
            'music_raga_api_history' => 'request_id,horoscope_history_id,recommendation_history_id,provider,api_name,attempt_no,request_payload,response_payload,http_status,status,error_code,error_message,response_time_ms,response_size_bytes,payload_expires_at,created_at,access_source',
            'prediction_requests' => 'email,status,date_of_birth,time_of_birth,latitude,longitude,timezone,place_of_birth,country,country_code,birth_payload,raw_astrology_response,normalized_astrology_data,completed_at',
        ] as $table => $columns) {
            DB::statement("CREATE TABLE $table (id integer primary key, $columns)");
        }
        DB::statement("INSERT INTO music_rasis VALUES(1,'mesham','Mesham','Tamil','Aries',1)");
        DB::statement("INSERT INTO music_dasha_bhukti_rules VALUES(41,'mesham','mars',1,'moon',1,1,2,1,3)");
        DB::statement("INSERT INTO music_question_master VALUES(1,'Q1',1,'Personal','Tamil',7)");
        DB::statement("INSERT INTO music_question_raga_rules VALUES(42,'mesham','Q1','venus',1,2,1,2,5)");
        DB::statement("INSERT INTO music_melakarta_ragas VALUES(1,1,'A'),(2,2,'B')");
        DB::statement("INSERT INTO music_melakarta_raga_details VALUES(1,1,'One'),(2,2,'Two')");
        DB::statement("INSERT INTO music_melakarta_videos VALUES(1,'abcdefghijk','Tune',null,null,'CLIENT_REPORTED','PUBLISH')");
        DB::statement("INSERT INTO music_melakarta_raga_videos VALUES
            (1,1,'PIANO','abcdefghijk',null,'PUBLISH','SOURCE_MAPPED',1,null),
            (2,2,'PIANO','abcdefghijk',null,'PUBLISH','SOURCE_MAPPED',1,null),
            (3,1,'MOVIE','abcdefghijk',null,'PUBLISH','PENDING_REVIEW',2,null),
            (4,1,'MOVIE','abcdefghijk',null,'UNPUBLISH','APPROVED',3,null)");
    }

    private function provider(): void
    {
        $period = ['start' => '1-1-2020 0:0', 'end' => '1-1-2090 0:0'];
        Http::fake([
            '*/major_vdasha' => Http::response([['planet' => 'Mars'] + $period]),
            '*/sub_vdasha/Mars' => Http::response([['planet' => 'Moon'] + $period]),
            '*/astro_details' => Http::response(['ascendant' => 'Aries']),
            '*/planets' => Http::response(array_map(fn ($name) => compact('name') + ['sign' => 'Aries', 'house' => 1],
                explode(' ', 'Sun Moon Mars Mercury Jupiter Venus Saturn Rahu Ketu'))),
            '*/current_vdasha' => Http::response(['major' => ['planet' => 'Mars'] + $period, 'minor' => ['planet' => 'Moon'] + $period]),
        ]);
    }

    private function guest(): array
    {
        return ['X-Music-Session' => $this->getJson(self::ROOT.'questions')->assertOk()->assertJsonPath('profile', null)->json('guest_session')];
    }

    public function test_guest_chart_reuse_question_and_isolation(): void
    {
        $this->provider();
        $guest = $this->guest();
        $chart = $this->postJson(self::ROOT.'horoscope', self::BIRTH + ['actor_id' => 100], $guest)->assertOk()
            ->assertJsonCount(9, 'planetary_positions')->assertJsonCount(3, 'recommendations')
            ->assertJsonCount(1, 'recommendations.0.videos')->assertJsonPath('recommendations.2.raga_number', 1)
            ->assertJsonPath('recommendations.1.videos.0.youtube_video_id', 'abcdefghijk')->assertJsonMissingPath('timeline');
        Http::assertSentCount(3);
        $token = $chart->json('context');
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk()->assertJsonPath('context', $token);
        $input = ['context' => $token, 'question_code' => 'Q1', 'lord_house' => 12, 'planet_houses' => ['venus' => 12]];
        $this->postJson(self::ROOT.'question', $input, $this->guest())->assertStatus(410);
        $this->postJson(self::ROOT.'question', $input, $guest)->assertOk()->assertJsonPath('recommendations.0.raga_number', 2);
        $this->assertDatabaseHas('music_raga_recommendation_history', ['actor_type' => 'GUEST', 'actor_id' => null, 'matched_rule_id' => 41, 'api_call_count' => 3]);
        $this->assertDatabaseHas('music_raga_recommendation_history', ['matched_rule_id' => 42, 'api_call_count' => 0]);
        $this->assertDatabaseHas('music_raga_api_history', ['access_source' => 'PUBLIC_MUSIC', 'request_payload' => null, 'horoscope_history_id' => 1]);
        $this->assertDatabaseCount('music_raga_calculation_history', 1);
        $this->getJson('/api/admin/raga-recommendations/history')->assertUnauthorized();
        Http::assertSentCount(3);
    }

    public function test_budget_validation_and_busy_lock(): void
    {
        $this->provider();
        $guest = $this->guest();
        $this->postJson(self::ROOT.'horoscope', ['date_of_birth' => '2022-02-31'] + self::BIRTH, $guest)->assertStatus(422);
        $lock = Cache::lock('public-music:'.hash('sha256', $guest['X-Music-Session']).':busy', 60);
        $lock->get();
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertStatus(409);
        $lock->release();
        config(['music.provider_calls_per_day' => 2]);
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertStatus(429);
        Http::assertNothingSent();
    }

    public function test_customer_prefill_and_identity(): void
    {
        $this->provider();
        DB::table('prediction_requests')->insert(self::BIRTH + ['email' => 'a@example.test', 'status' => 'completed',
            'birth_payload' => '{}', 'raw_astrology_response' => '{}', 'normalized_astrology_data' => '{}']);
        Sanctum::actingAs((new User)->forceFill(['id' => 7, 'email' => 'a@example.test']));
        $this->getJson(self::ROOT.'questions')->assertJsonPath('profile.date_of_birth', '1975-02-07');
        $token = $this->postJson(self::ROOT.'horoscope', ['time_of_birth' => '01:30'] + self::BIRTH)->assertOk()->json('context');
        $this->getJson('/api/admin/raga-recommendations/history')->assertForbidden();
        $this->getJson('/api/admin/raga-recommendations/recommendation-history/1/validate')->assertForbidden();
        $this->assertDatabaseHas('prediction_requests', ['time_of_birth' => '12:30']);
        $this->assertDatabaseHas('music_raga_recommendation_history', ['actor_type' => 'CUSTOMER', 'actor_id' => 7, 'access_source' => 'PUBLIC_MUSIC']);
        Sanctum::actingAs((new User)->forceFill(['id' => 8]));
        $this->postJson(self::ROOT.'question', ['context' => $token, 'question_code' => 'Q1'])->assertStatus(410);
        Http::assertSentCount(3);
    }

    public function test_admin_chart_matches_public_but_preserves_timeline_and_attribution(): void
    {
        $this->provider();
        $public = $this->postJson(self::ROOT.'horoscope', self::BIRTH, $this->guest())->assertOk();
        Sanctum::actingAs((new AdminUser)->forceFill(['id' => 11, 'is_active' => true]));
        $admin = $this->postJson('/api/admin/raga-recommendations/horoscope', self::BIRTH)
            ->assertOk()->assertJsonPath('data.api_call_count', 5)->assertJsonPath('data.timeline.timeline_fetched', true);
        foreach (['lagna', 'current_dasha', 'current_bhukti'] as $field) {
            $this->assertSame($admin->json('data.'.$field), $public->json($field));
        }
        foreach ($public->json('planetary_positions') as $i => $planet) {
            $this->assertSame($planet, array_intersect_key($admin->json('data.planetary_positions.'.$i), $planet));
        }
        $this->assertDatabaseHas('music_raga_recommendation_history', ['actor_type' => 'ADMIN', 'access_source' => 'ADMIN_LAB', 'api_call_count' => 5]);
        $this->assertSame(5, DB::table('music_raga_api_history')->where('access_source', 'ADMIN_LAB')->count());
        $path = '/api/admin/raga-recommendations/';
        $this->getJson($path.'recommendation-history?access_source=PUBLIC_MUSIC')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson($path.'recommendation-history/2/validate')->assertOk()->assertJsonPath('data.original.matches', true);
        $this->postJson($path.'dasha-bhukti', [
            'horoscope_context_token' => $admin->json('data.horoscope_context_token'),
            'lagna_code' => 'mesham', 'dasha_lord' => 'mars', 'bhukti_lord' => 'moon',
            'dasha_house' => 9, 'bhukti_house' => 12,
        ])->assertOk()->assertJsonPath('data.retrievals.total', 2)->assertJsonPath('data.retrievals.cache', 1);
        $this->postJson($path.'recommendation-history/3/retest')->assertOk();
        $this->getJson($path.'history/2')->assertOk()->assertJsonPath('data.retrievals.total', 2);
        Http::assertSentCount(8);
    }

    public function test_changed_birth_expiry_hourly_limit_and_reuse(): void
    {
        $this->provider();
        config(['music.calculations_per_hour' => 2]);
        $guest = $this->guest();
        $first = $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk()->json('context');
        $second = ['time_of_birth' => '12:31'] + self::BIRTH;
        $token = $this->postJson(self::ROOT.'horoscope', $second, $guest)->assertOk()->json('context');
        $this->assertNotSame($first, $token);
        $this->postJson(self::ROOT.'question', ['context' => $first, 'question_code' => 'Q1'], $guest)->assertStatus(410);
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertStatus(429);
        $this->postJson(self::ROOT.'horoscope', $second, $guest)->assertOk()->assertJsonPath('context', $token);
        $this->travel(121)->minutes();
        $this->postJson(self::ROOT.'question', ['context' => $token, 'question_code' => 'Q1'], $guest)->assertStatus(410);
        Http::assertSentCount(6);
    }

    public function test_period_expiry_caps_context_even_before_cache_limit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2089-12-31 23:59:00', config('services.business_timezone', 'Asia/Kolkata')));
        $this->provider();
        $guest = $this->guest();
        $token = $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk()->json('context');
        $this->travel(2)->minutes();
        $this->postJson(self::ROOT.'question', ['context' => $token, 'question_code' => 'Q1'], $guest)->assertStatus(410);
        Http::assertSentCount(3);
    }

    public function test_confirmed_meenam_sample_and_cached_retrievals(): void
    {
        DB::statement("INSERT INTO music_rasis VALUES(2,'meenam','Meenam','Tamil','Pisces',12)");
        DB::statement("INSERT INTO music_dasha_bhukti_rules VALUES(114889,'meenam','rahu',9,'saturn',4,16,20,15,928)");
        $index = 0;
        foreach ([16 => 1, 20 => 8, 15 => 2] as $number => $movies) {
            DB::table('music_melakarta_ragas')->insert(['raga_number' => $number, 'raga_name_ta' => 'Tamil']);
            foreach (['PIANO', 'CLASSICAL', ...array_fill(0, $movies, 'MOVIE')] as $category) {
                $id = sprintf('video%06d', ++$index);
                DB::table('music_melakarta_videos')->insert(['youtube_video_id' => $id, 'status' => 'PUBLISH']);
                DB::table('music_melakarta_raga_videos')->insert([
                    'youtube_video_id' => $id, 'status' => 'PUBLISH', 'review_status' => 'APPROVED',
                    'category' => $category, 'raga_number' => $number, 'source_references' => 'Sheet1!A'.$index,
                ]);
            }
        }
        $period = ['start' => '1-1-2020 0:0', 'end' => '1-1-2090 0:0'];
        Http::fake([
            '*/astro_details' => Http::response(['ascendant' => 'Pisces']),
            '*/planets' => Http::response(array_map(function ($name) {
                [$sign, $house] = match ($name) {
                    'Rahu' => ['Scorpio', 9], 'Saturn' => ['Gemini', 4], default => ['Pisces', 1],
                };
                return compact('name', 'sign', 'house');
            }, explode(' ', 'Sun Moon Mars Mercury Jupiter Venus Saturn Rahu Ketu'))),
            '*/current_vdasha' => Http::response(['major' => ['planet' => 'Rahu'] + $period, 'minor' => ['planet' => 'Saturn'] + $period]),
        ]);
        $guest = $this->guest();
        foreach (range(1, 3) as $i) {
            $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk()
                ->assertJsonPath('recommendations.0.raga_number', 16)->assertJsonMissingPath('recommendations.0.videos.0.source_references');
        }
        $this->assertDatabaseCount('music_raga_calculation_history', 1);
        $this->assertDatabaseCount('music_raga_recommendation_history', 3);
        $path = '/api/admin/raga-recommendations/';
        $this->getJson($path.'recommendation-history/2/validate')->assertUnauthorized();
        Sanctum::actingAs((new AdminUser)->forceFill(['id' => 11, 'is_active' => true]));
        $this->getJson($path.'history')->assertOk()->assertJsonPath('data.items.0.retrievals.total', 3);
        $this->getJson($path.'history/1')->assertOk()->assertJsonPath('data.retrievals.cache', 2)
            ->assertJsonPath('data.retrievals.new', 1)->assertJsonPath('data.retrievals.public', 3);
        $this->getJson($path.'recommendation-history/2/validate')->assertOk()
            ->assertJsonPath('data.original.matches', true)->assertJsonPath('data.current.source', 'Serial #928')
            ->assertJsonPath('data.actual.raga_numbers', [16, 20, 15])->assertJsonCount(17, 'data.actual.video_ids')
            ->assertJsonCount(17, 'data.original.references')->assertJsonPath('data.chart_matches', true);
        $detail = $this->getJson($path.'recommendation-history/2')->assertOk()
            ->assertJsonPath('data.retrieval.origin', 'CACHE')->assertJsonPath('data.retrieval.video_count', 17);
        foreach ([16 => 1, 20 => 8, 15 => 2] as $n => $movies) {
            $detail->assertJsonPath("data.retrieval.by_raga.$n", ['PIANO' => 1, 'CLASSICAL' => 1, 'MOVIE' => $movies]);
        }
        Http::assertSentCount(3);
    }

    public function test_question_validation_master_changes_legacy_and_ist_boundaries(): void
    {
        $this->provider();
        $day = CarbonImmutable::parse('2026-06-12', 'Asia/Kolkata');
        $this->travelTo($day->subMinute());
        $guest = $this->guest();
        $context = $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk()->json('context');
        $this->travelTo($day);
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $guest)->assertOk();
        $this->postJson(self::ROOT.'question', ['context' => $context, 'question_code' => 'Q1'], $guest)->assertOk();
        $path = '/api/admin/raga-recommendations/';
        Sanctum::actingAs((new AdminUser)->forceFill(['id' => 11, 'is_active' => true]));
        $token = $this->getJson($path.'history/1')->assertOk()->json('data.horoscope_context_token');
        $this->postJson($path.'horoscope-question', ['horoscope_context_token' => $token, 'question_code' => 'Q1'])
            ->assertOk()->assertJsonPath('data.retrievals.admin', 1);
        $this->getJson($path.'history/1')->assertOk()->assertJsonPath('data.retrievals.total', 4)
            ->assertJsonPath('data.retrievals.last_ist', '2026-06-12 00:00:00');
        $this->getJson('/api/admin/website-traffic?period=today')->assertOk()
            ->assertJsonPath('data.music_recommendations.retrievals', 2)
            ->assertJsonPath('data.music_recommendations.videos', 2)
            ->assertJsonPath('data.page_views', 0);
        $report = app(\App\Services\RagaRetrievalReport::class);
        $this->assertSame(['retrievals' => 2, 'ragas' => 4, 'videos' => 2, 'unique_horoscopes' => 1,
            'current_period' => 1, 'life_concern' => 1, 'unknown_videos' => 0], $report->publicTotals($day, $day->addDay()));
        DB::table('music_melakarta_videos')->update(['status' => 'UNPUBLISH']);
        $this->getJson($path.'recommendation-history/3/validate')->assertOk()
            ->assertJsonPath('data.actual.raga_numbers', [2, 1, 2])->assertJsonPath('data.original.source', 'Excel row 5')
            ->assertJsonPath('data.original.matches', true)->assertJsonPath('data.original.categories.MOVIE', 0)
            ->assertJsonPath('data.current.unexpected', ['abcdefghijk'])->assertJsonPath('data.master_changed', true);
        $row = DB::table('music_raga_recommendation_history')->where('id', 2);
        $legacy = json_decode($row->value('result_json'), true);
        unset($legacy['retrieval'], $legacy['expected']);
        $row->update(['result_json' => json_encode($legacy)]);
        $this->getJson($path.'recommendation-history/2/validate')->assertOk()
            ->assertJsonPath('data.original', null)->assertJsonPath('data.current.missing', null)
            ->assertJsonPath('data.actual.video_ids', null)->assertJsonPath('data.current.rule_matches', true);
        $this->assertSame(1, $report->publicTotals($day, $day->addDay())['unknown_videos']);
        Http::assertSentCount(3);
    }

    public function test_music_analytics_uses_saved_distinct_ragas_and_ist_windows(): void
    {
        $url = '/api/admin/music/recommendation-analytics';
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Kolkata'));
        config(['app.timezone' => 'UTC']);
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs((new User)->forceFill(['id' => 1]));
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs((new AdminUser)->forceFill(['id' => 11, 'is_active' => true]));
        $this->getJson($url.'?period=all')->assertOk()->assertJsonPath('data.retrievals', 0)
            ->assertJsonPath('data.unique_ragas', 0)->assertJsonPath('data.ranking', [])
            ->assertJsonPath('data.daily', [])->assertJsonPath('data.concerns', []);

        $insert = function ($time, $chart, $numbers, $origin, $question = null, $override = []) {
            $result = [
                'found' => true,
                'recommendations' => array_map(fn ($n) => ['raga_number' => $n], $numbers),
            ];
            if ($origin) {
                $result['retrieval'] = ['video_count' => 4, 'origin' => $origin];
            }
            DB::table('music_raga_recommendation_history')->insert($override + [
                'created_at' => $time, 'horoscope_history_id' => $chart, 'status' => 'SUCCESS',
                'action_type' => $question ? 'QUESTION' : 'DASHA_BHUKTI', 'question_code' => $question,
                'access_source' => 'PUBLIC_MUSIC', 'actor_type' => 'GUEST', 'result_json' => json_encode($result),
            ]);
        };
        $insert('2026-10-04 10:00:00', 8, [72], 'NEW');
        $insert('2026-12-17 18:29:59', 9, [71], 'NEW');
        $insert('2026-12-17 18:30:00', 1, [1, 2, 1], null);
        $insert('2026-12-23 18:29:59', 1, [1, 1, 1], 'NEW');
        $insert('2026-12-23 18:30:00', 1, [2, 1, 2], 'CACHE');
        $insert('2026-12-24 02:00:00', 2, [2, 3, 1], 'CACHE', 'Q1');
        $insert('2026-12-24 02:01:00', 2, [5, 4, 3], 'CACHE', 'Q1');
        $insert('2026-12-24 02:02:00', 2, [6], 'CACHE', 'Q2');
        foreach ([['access_source' => 'ADMIN_LAB'], ['actor_type' => 'ADMIN'], ['status' => 'NO_MATCH'],
            ['action_type' => 'HISTORY_VIEW'], ['input_json' => '{"retest_of_recommendation_history_id":1}']] as $override) {
            $insert('2026-12-24 02:03:00', 4, [70], 'NEW', null, $override);
        }

        $data = $this->getJson($url)->assertOk()->assertJsonPath('data.from', '2026-12-18')
            ->assertJsonPath('data.to', '2026-12-24')->assertJsonPath('data.unique_horoscopes', 2)
            ->assertJsonPath('data.ragas', 12)->assertJsonPath('data.unique_ragas', 6)
            ->assertJsonPath('data.videos', 20)->assertJsonPath('data.unknown_videos', 1)
            ->assertJsonPath('data.unknown_origins', 1)->assertJsonPath('data.current_period', 3)
            ->assertJsonPath('data.life_concern', 3)->assertJsonPath('data.retrievals', 6)
            ->assertJsonPath('data.daily.2026-12-24', ['retrievals' => 4, 'new' => 0, 'cache' => 1, 'concerns' => 3, 'unknown' => 0])
            ->assertJsonPath('data.daily.2026-12-23.new', 1)
            ->assertJsonPath('data.ranking.0', ['number' => 1, 'name' => 'One', 'times' => 4, 'horoscopes' => 2])
            ->assertJsonPath('data.concerns.0', ['code' => 'Q1', 'label' => 'Tamil', 'times' => 2])
            ->assertJsonPath('data.concerns.1.label', null)->json('data');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($data['ranking'], 'number'));
        $legacy = $this->getJson('/api/admin/website-traffic?period=last7')->assertOk()->json('data.music_recommendations');
        $this->assertSame($legacy, array_intersect_key($data, $legacy));
        foreach (['today' => 4, 'yesterday' => 1, 'last7' => 6, 'last30' => 7, 'all' => 8,
            'custom&from=2026-12-18&to=2026-12-23' => 2] as $period => $expected) {
            $this->getJson($url.'?period='.$period)->assertOk()->assertJsonPath('data.retrievals', $expected);
        }
        foreach (['week', 'custom', 'custom&from=2026-12-23&to=2026-12-22', 'custom&from=2026-12-23&to=2026-12-25'] as $period) {
            $this->getJson($url.'?period='.$period)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_failed_call_count_and_redaction(): void
    {
        Http::fake(['*' => Http::response(['message' => 'private data'], 500)]);
        $this->postJson(self::ROOT.'horoscope', self::BIRTH, $this->guest())->assertStatus(502)->assertDontSee('private data');
        $this->assertDatabaseHas('music_raga_recommendation_history', ['api_call_count' => 1, 'status' => 'PROVIDER_ERROR']);
        Http::assertSentCount(1);
    }
}
