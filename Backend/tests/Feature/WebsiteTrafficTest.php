<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebsiteTrafficTest extends TestCase
{
    use RefreshDatabase;

    private const TRACK = '/api/website-traffic/page-view';
    private const REPORT = '/api/admin/website-traffic';
    private const ORIGIN = ['Origin' => 'https://yourgoodtime.in'];

    public function test_guest_page_views_are_counted_in_kolkata_minute_buckets(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 18:29:00 UTC'));
        $mobile = [...self::ORIGIN, 'User-Agent' => 'Mozilla/5.0 (Linux; Android 12) Chrome/122 Mobile Safari/537.36'];
        $this->postJson(self::TRACK, ['page' => 'video'], $mobile)->assertNoContent()->assertHeaderMissing('Set-Cookie');
        $this->postJson(self::TRACK, ['page' => 'video'], $mobile)->assertNoContent();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 18:30:00 UTC'));
        $this->postJson(self::TRACK, ['page' => 'video'], $mobile)->assertNoContent();
        $this->postJson(self::TRACK, ['page' => 'home'], [...self::ORIGIN, 'User-Agent' => 'Mozilla/5.0 (iPad) Mobile'])->assertNoContent();
        $this->postJson(self::TRACK, ['page' => 'home'], [...self::ORIGIN, 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox'])->assertNoContent();
        $this->postJson(self::TRACK, ['page' => 'home'], [...self::ORIGIN, 'User-Agent' => ''])->assertNoContent();

        $this->assertDatabaseCount('website_traffic_stats', 5);
        $this->assertDatabaseHas('website_traffic_stats', [
            'visit_date' => '2026-12-10', 'visit_hour' => 23, 'visit_minute' => 59, 'page_name' => 'video', 'device_category' => 'mobile', 'page_views' => 2,
        ]);
        $this->assertDatabaseHas('website_traffic_stats', [
            'visit_date' => '2026-12-11', 'visit_hour' => 0, 'visit_minute' => 0, 'page_name' => 'video', 'device_category' => 'mobile', 'page_views' => 1,
        ]);
        foreach (['desktop', 'tablet', 'unknown'] as $device) {
            $this->assertDatabaseHas('website_traffic_stats', [
                'visit_date' => '2026-12-11', 'visit_hour' => 0, 'page_name' => 'home', 'device_category' => $device, 'page_views' => 1,
            ]);
        }
    }

    public function test_tracking_requires_an_allowed_origin_and_a_fixed_page_and_skips_bots(): void
    {
        $this->postJson(self::TRACK, ['page' => 'home'])->assertNoContent(403);
        $this->postJson(self::TRACK, ['page' => 'home'], ['Origin' => 'https://untrusted.example'])->assertNoContent(403);
        $this->postJson(self::TRACK, ['page' => 'home'], ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'])->assertNoContent(403);
        $this->post(self::TRACK, ['page' => 'home'], self::ORIGIN)->assertNoContent(415);
        $this->postJson(self::TRACK, ['page' => str_repeat('a', 129)], self::ORIGIN)->assertNoContent(413);
        $this->postJson(self::TRACK, ['page' => 'admin'], self::ORIGIN)->assertNoContent(422);
        $this->postJson(self::TRACK, ['page' => '/videos/123'], self::ORIGIN)->assertNoContent(422);
        $this->postJson(self::TRACK, ['page' => 'video', 'url' => '/videos/123?token=test'], self::ORIGIN)->assertNoContent(422);
        foreach (['Googlebot', 'facebookexternalhit', 'HeadlessChrome', 'GPTBot'] as $agent) {
            $this->postJson(self::TRACK, ['page' => 'home'], [...self::ORIGIN, 'User-Agent' => $agent])->assertNoContent();
        }
        $this->assertDatabaseEmpty('website_traffic_stats');

        RateLimiter::increment('website-traffic:page-views', 60, 1200);
        $this->postJson(self::TRACK, ['page' => 'home'], self::ORIGIN)->assertNoContent(429)->assertHeader('Retry-After');
        $this->assertDatabaseEmpty('website_traffic_stats');
    }

    public function test_customer_and_entry_page_codes_are_accepted_without_a_customer_identifier(): void
    {
        foreach ([
            'site_entry', 'language', 'customer_account_loading', 'customer_dashboard', 'customer_profile',
            'customer_predictions', 'customer_future_predictions', 'customer_remedies', 'customer_appointments',
        ] as $page) {
            $this->postJson(self::TRACK, ['page' => $page], self::ORIGIN)->assertNoContent();
            $this->assertDatabaseHas('website_traffic_stats', ['page_name' => $page, 'page_views' => 1]);
        }

        $this->postJson(self::TRACK, ['page' => 'customer_dashboard', 'user_id' => 12], self::ORIGIN)->assertNoContent(422);
        $this->postJson(self::TRACK, ['page' => 'admin_sign_in'], self::ORIGIN)->assertNoContent();
        $this->assertDatabaseMissing('website_traffic_stats', ['page_name' => 'admin_sign_in']);
    }

    public function test_reports_require_an_admin_and_aggregate_selected_dates_and_time_of_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00', 'Asia/Kolkata'));
        foreach ([
            ['2026-12-11', 1, 'home', 'mobile', 5],
            ['2026-12-10', 1, 'video', 'tablet', 3],
            ['2026-12-09', 10, 'home', 'desktop', 7],
            ['2026-12-05', 10, 'home', 'desktop', 2],
            ['2026-12-04', 10, 'home', 'unknown', 4],
            ['2026-11-12', 10, 'home', 'desktop', 8],
            ['2026-11-11', 10, 'home', 'desktop', 9],
            ['2026-12-12', 1, 'home', 'mobile', 6],
            ['2026-12-10', 1, 'admin_sign_in', 'desktop', 13],
            ['2026-11-11', 1, 'admin_sign_in', 'desktop', 25],
        ] as $bucket) {
            DB::table('website_traffic_stats')->insert(array_combine(
                ['visit_date', 'visit_hour', 'page_name', 'device_category', 'page_views'], $bucket,
            ));
        }

        $this->getJson(self::REPORT)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['created_at' => '2026-12-11 01:08:00']), 'sanctum')->getJson(self::REPORT)->assertForbidden();
        User::factory()->create(['created_at' => '2026-12-09 10:03:00']);
        $this->actingAs(AdminUser::query()->create([
            'name' => 'Traffic Admin', 'email' => 'traffic-admin@example.test', 'password' => 'test-password', 'is_active' => true,
        ]), 'sanctum');

        $this->getJson(self::REPORT)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.timezone', 'Asia/Kolkata')
            ->assertJsonPath('data.summary', ['today' => 5, 'yesterday' => 3, 'last7' => 17, 'last30' => 29])
            ->assertJsonPath('data.from', '2026-12-05')
            ->assertJsonPath('data.page_views', 17)
            ->assertJsonPath('data.registrations', 2)
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonPath('data.daily.1', ['date' => '2026-12-06', 'page_views' => 0, 'registrations' => 0])
            ->assertJsonCount(24, 'data.hourly')
            ->assertJsonPath('data.hourly.1', ['hour' => 1, 'page_views' => 8, 'registrations' => 1])
            ->assertJsonPath('data.pages.0', ['page' => 'home', 'name' => 'Home', 'page_views' => 14])
            ->assertJsonPath('data.devices.2', ['device' => 'tablet', 'page_views' => 3])
            ->assertJsonPath('data.devices.3', ['device' => 'unknown', 'page_views' => 0]);
        $this->getJson(self::REPORT.'?period=today')->assertOk()->assertJsonPath('data.page_views', 5)
            ->assertJsonCount(9, 'data.timeline')
            ->assertJsonPath('data.timeline.1.registrations', 1)
            ->assertJsonPath('data.timeline.1.page_views', 5)
            ->assertJsonPath('data.pages.0.last_view_at', '2026-12-11T01:00:00+05:30')
            ->assertJsonPath('data.pages.0.last_view_precision', 'hour');
        $this->getJson(self::REPORT.'?period=yesterday')->assertOk()->assertJsonPath('data.page_views', 3);
        $this->getJson(self::REPORT.'?period=week')->assertOk()
            ->assertJsonPath('data.from', '2026-12-07')
            ->assertJsonPath('data.to', '2026-12-11')
            ->assertJsonPath('data.page_views', 15)
            ->assertJsonCount(5, 'data.daily');
        $this->getJson(self::REPORT.'?period=month')->assertOk()
            ->assertJsonPath('data.from', '2026-12-01')
            ->assertJsonPath('data.page_views', 21)
            ->assertJsonPath('data.daily.8.registrations', 1);
        $this->getJson(self::REPORT.'?period=last30')->assertOk()->assertJsonPath('data.page_views', 29);
        $this->getJson(self::REPORT.'?period=custom&from=2026-11-10&to=2026-11-11')
            ->assertOk()->assertJsonPath('data.page_views', 9)->assertJsonPath('data.summary.last30', 29);
        $this->getJson(self::REPORT.'?period=custom&from=2026-12-12&to=2026-12-12')->assertUnprocessable();
        $this->getJson(self::REPORT.'?period=custom&from=2026-12-10&to=2026-12-09')->assertUnprocessable();
        $this->getJson(self::REPORT.'?period=custom&from=2024-01-01&to=2026-12-11')->assertUnprocessable();
    }

    public function test_today_reports_the_latest_recorded_minute_per_page_across_devices(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00', 'Asia/Kolkata'));
        foreach ([
            ['home', 'desktop', 6, 59, 3],
            ['home', 'mobile', 7, 0, 2],
            ['home', 'desktop', 7, 14, 1],
            ['video', 'desktop', 6, 45, 1],
            ['video', 'mobile', 7, 60, 1],
            ['admin_sign_in', 'desktop', 7, 22, 4],
        ] as $bucket) {
            DB::table('website_traffic_stats')->insert(['visit_date' => '2026-12-11', ...array_combine(
                ['page_name', 'device_category', 'visit_hour', 'visit_minute', 'page_views'], $bucket,
            )]);
        }
        $this->actingAs(AdminUser::query()->create([
            'name' => 'Traffic Admin', 'email' => 'traffic-admin@example.test', 'password' => 'test-password', 'is_active' => true,
        ]), 'sanctum');

        $this->getJson(self::REPORT.'?period=today')->assertOk()
            ->assertJsonCount(2, 'data.pages')
            ->assertJsonPath('data.pages.0', [
                'page' => 'home', 'name' => 'Home', 'page_views' => 6,
                'last_view_at' => '2026-12-11T07:14:00+05:30', 'last_view_precision' => 'minute',
            ])
            ->assertJsonPath('data.pages.1', [
                'page' => 'video', 'name' => 'Video', 'page_views' => 2,
                'last_view_at' => '2026-12-11T07:00:00+05:30', 'last_view_precision' => 'hour',
            ]);
    }

    public function test_last_hour_uses_sixty_minute_buckets_across_midnight_and_converts_registration_timestamps(): void
    {
        config(['app.timezone' => 'UTC']);
        foreach (['18:04:59', '18:05:00', '18:31:00', '19:04:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse("2026-12-10 {$time} UTC"));
            $this->postJson(self::TRACK, ['page' => 'home'], self::ORIGIN)->assertNoContent();
            User::factory()->create(['created_at' => "2026-12-10 {$time}"]);
        }
        DB::table('website_traffic_stats')->insert([
            'visit_date' => '2026-12-10', 'visit_hour' => 23, 'page_name' => 'home', 'device_category' => 'mobile', 'page_views' => 12,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 19:04:30 UTC'));
        $this->actingAs(AdminUser::query()->create([
            'name' => 'Traffic Admin', 'email' => 'traffic-admin@example.test', 'password' => 'test-password', 'is_active' => true,
        ]), 'sanctum');

        $this->getJson(self::REPORT.'?period=last_hour')->assertOk()
            ->assertJsonPath('data.from', '2026-12-10')
            ->assertJsonPath('data.to', '2026-12-11')
            ->assertJsonPath('data.page_views', 3)
            ->assertJsonPath('data.registrations', 3)
            ->assertJsonPath('data.summary.yesterday', 14)
            ->assertJsonCount(12, 'data.timeline')
            ->assertJsonPath('data.timeline.0', ['timestamp' => '2026-12-10T23:35:00+05:30', 'page_views' => 1, 'registrations' => 1])
            ->assertJsonPath('data.timeline.5', ['timestamp' => '2026-12-11T00:00:00+05:30', 'page_views' => 1, 'registrations' => 1])
            ->assertJsonPath('data.timeline.11', ['timestamp' => '2026-12-11T00:30:00+05:30', 'page_views' => 1, 'registrations' => 1]);
    }

    public function test_admin_report_explains_when_the_database_table_is_missing(): void
    {
        Schema::drop('website_traffic_stats');
        $this->getJson(self::REPORT)->assertUnauthorized();

        $this->actingAs(AdminUser::query()->create([
            'name' => 'Traffic Admin', 'email' => 'traffic-admin@example.test', 'password' => 'test-password', 'is_active' => true,
        ]), 'sanctum');

        $this->getJson(self::REPORT)->assertServiceUnavailable()
            ->assertJsonPath('code', 'website_traffic_setup_required');
    }
}
