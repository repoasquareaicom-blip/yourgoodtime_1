<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\AstrologerAppointment;
use App\Models\PaymentTransaction;
use App\Models\PredictionEntitlement;
use App\Models\PredictionProduct;
use App\Models\PredictionRequest;
use App\Models\PredictionResult;
use App\Models\TempleRemedyRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_filters_activity_and_counts_one_demographic_profile_per_user(): void
    {
        config(['app.timezone' => 'Asia/Kolkata']);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 13:00', 'Asia/Kolkata'));
        $user = User::factory()->create(['created_at' => '2026-12-03 00:15:00']);
        User::factory()->create(['created_at' => '2026-12-01 12:00:00']);
        $birth = [
            'full_name' => 'Dashboard test user',
            'date_of_birth' => '1997-05-03',
            'time_of_birth' => '14:30',
            'place_of_birth' => 'Chennai',
            'latitude' => 13.0827,
            'longitude' => 80.2707,
            'email' => strtoupper($user->email),
            'birth_payload' => [],
        ];
        $profile = PredictionRequest::query()->create([...$birth, 'request_uuid' => Str::uuid()]);
        $product = PredictionProduct::query()->create([
            'code' => 'DASHBOARD_FUTURE',
            'name' => 'Future prediction',
            'prediction_type' => 'future',
            'price_inclusive_tax_minor' => 10000,
        ]);
        $payment = PaymentTransaction::query()->create([
            'prediction_request_id' => $profile->id,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'provider' => 'razorpay',
            'amount_minor' => 10000,
            'currency' => 'INR',
            'status' => 'CAPTURED',
        ]);
        $entitlement = PredictionEntitlement::query()->create([
            'prediction_request_id' => $profile->id,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'payment_transaction_id' => $payment->id,
            'prediction_type' => 'future',
            'purchased_at' => '2026-12-03 11:15:00',
            'access_start_year' => 2027,
            'access_end_year' => 2027,
            'starts_at' => now(),
            'expires_at' => now()->addYear(),
            'status' => 'ACTIVE',
        ]);
        PredictionResult::query()->create([
            'prediction_request_id' => $profile->id,
            'prediction_entitlement_id' => $entitlement->id,
            'prediction_type' => 'future',
            'status' => 'completed',
            'result_payload' => [],
        ]);
        TempleRemedyRequest::query()->create([
            'user_id' => $user->id, 'problem_text' => 'Test request', 'submitted_at' => '2026-12-03 12:00:00',
        ]);
        AstrologerAppointment::query()->create([
            'user_id' => $user->id, 'appointment_number' => 'STATS-1', 'preferred_date' => '2026-12-10',
            'preferred_time' => '12:30', 'duration_minutes' => 30,
        ]);

        $this->getJson('/api/admin/statistics')->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/statistics')->assertForbidden();
        $this->actingAs($this->admin(), 'sanctum');
        $this->getJson('/api/admin/users/recent?cohort=unsent')
            ->assertOk()
            ->assertJsonPath('recipients.data.0.date_of_birth', '1997-05-03')
            ->assertJsonPath('recipients.data.1.date_of_birth', null);
        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('data.0.date_of_birth', '1997-05-03')
            ->assertJsonPath('data.1.date_of_birth', null);
        $this->getJson('/api/admin/statistics?period=today')
            ->assertOk()
            ->assertJsonPath('data.unit', 'hour')
            ->assertJsonPath('data.totals', ['registrations' => 1, 'future_predictions' => 1, 'temple_remedies' => 1, 'appointments' => 1])
            ->assertJsonPath('data.points.0.registrations', 1)
            ->assertJsonPath('data.points.11.future_predictions', 1)
            ->assertJsonPath('data.demographics.age.25–34', 1)
            ->assertJsonMissingPath('data.demographics.gender');
        $this->getJson('/api/admin/statistics')
            ->assertOk()
            ->assertJsonPath('data.unit', 'month')
            ->assertJsonPath('data.totals.registrations', 2)
            ->assertJsonPath('data.demographics.age.Unknown', 1);
        $this->getJson('/api/admin/statistics?period=week')
            ->assertOk()
            ->assertJsonPath('data.from', '2026-11-30')
            ->assertJsonPath('data.unit', 'day');
        $this->getJson('/api/admin/statistics?period=custom&from=2026-12-01&to=2026-12-02')
            ->assertOk()
            ->assertJsonPath('data.totals.registrations', 1)
            ->assertJsonPath('data.totals.future_predictions', 0);
        $this->getJson('/api/admin/statistics?period=custom&from=2026-12-03&to=2026-12-01')
            ->assertUnprocessable();
    }

    public function test_today_uses_india_time_even_if_the_database_stores_utc(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 04:00:00', 'Asia/Kolkata'));
        User::factory()->create(['created_at' => '2026-12-02 18:29:59']);
        User::factory()->create(['created_at' => '2026-12-02 18:30:00']);

        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/statistics?period=today')
            ->assertOk()
            ->assertJsonPath('data.totals.registrations', 1)
            ->assertJsonPath('data.points.0.registrations', 1);
    }

    public function test_recent_users_are_admin_only_and_return_the_ten_newest_registrations(): void
    {
        $oldest = User::factory()->create(['created_at' => now()->subDay()]);
        User::factory()->count(9)->create(['created_at' => now()->subHour()]);
        $latest = User::factory()->create(['created_at' => now()]);
        $endpoint = '/api/admin/users/recent';

        $this->getJson($endpoint)->assertUnauthorized();
        $this->actingAs($oldest, 'sanctum')->getJson($endpoint)->assertForbidden();
        $this->actingAs($this->admin(), 'sanctum')->getJson($endpoint)
            ->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.0.email', $latest->email)
            ->assertJsonMissing(['id' => $oldest->id])
            ->assertJsonMissingPath('data.0.password');
    }

    public function test_recent_user_cohort_supports_dashboard_row_limits(): void
    {
        $users = User::factory()->count(101)->create(['created_at' => now()]);
        $this->actingAs($this->admin(), 'sanctum');

        foreach ([10, 25, 100] as $limit) {
            $this->getJson("/api/admin/users/recent?cohort=recent&summary=1&limit={$limit}")
                ->assertOk()
                ->assertJsonCount($limit, 'recipients.data')
                ->assertJsonPath('recipients.total', 101)
                ->assertJsonPath('recipients.data.0.id', $users->last()->id)
                ->assertJsonPath('counts.unsent', 101);
        }

        $this->getJson('/api/admin/users/recent?cohort=unsent&limit=25')
            ->assertOk()->assertJsonCount(10, 'recipients.data');
        $this->getJson('/api/admin/users/recent?cohort=recent&limit=101')->assertUnprocessable();
    }

    public function test_email_recipient_counts_and_templates_use_successful_sends_and_the_india_calendar(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Kolkata'));
        $older = User::factory()->create(['created_at' => '2026-12-02 18:29:59']);
        $legacy = User::factory()->create(['created_at' => '2026-12-02 18:30:00']);
        $unsent = User::factory()->create(['created_at' => '2026-12-02 19:00:00']);
        $manual = User::factory()->create(['created_at' => '2026-12-03 02:00:00']);
        $message = [
            'sender_email' => 'sender@example.test', 'sender_name' => 'Sender', 'admin_name' => 'Admin',
            'subject' => 'Welcome', 'body' => 'Hello', 'created_at' => now(), 'sent_at' => now(),
        ];
        DB::table('customer_email_messages')->insert([
            [...$message, 'recipient_user_id' => null, 'recipient_email' => strtoupper($legacy->email), 'template_name' => 'Welcome'],
            [...$message, 'recipient_user_id' => $legacy->id, 'recipient_email' => $legacy->email, 'template_name' => 'Welcome'],
            [...$message, 'recipient_user_id' => $unsent->id, 'recipient_email' => $unsent->email, 'template_name' => 'Failed', 'sent_at' => null],
            [...$message, 'recipient_user_id' => $manual->id, 'recipient_email' => $manual->email, 'template_name' => null],
        ]);

        $this->actingAs($this->admin(), 'sanctum');
        $endpoint = '/api/admin/users/recent';
        $this->getJson($endpoint.'?cohort=unsent&summary=1')->assertOk()
            ->assertJsonPath('counts', ['unsent' => 2, 'today' => 3, 'today-unsent' => 1, 'today-sent' => 2])
            ->assertJsonPath('recipients.total', 2)
            ->assertJsonPath('recipients.data.0.id', $unsent->id)
            ->assertJsonPath('recipients.data.0.email_sent', false)
            ->assertJsonPath('recipients.data.1.id', $older->id);
        $this->getJson($endpoint.'?cohort=today-sent')->assertOk()
            ->assertJsonPath('recipients.total', 2)
            ->assertJsonPath('recipients.data.0.id', $manual->id)
            ->assertJsonPath('recipients.data.0.email_sent', true)
            ->assertJsonPath('recipients.data.0.sent_email_templates', [])
            ->assertJsonPath('recipients.data.1.sent_email_templates', ['Welcome']);
        $this->getJson($endpoint.'?cohort=today-unsent')->assertOk()
            ->assertJsonPath('recipients.total', 1)
            ->assertJsonPath('recipients.data.0.id', $unsent->id);
    }

    public function test_recent_payments_include_manual_transactions_and_allow_the_admin_to_change_the_limit(): void
    {
        $user = User::factory()->create();
        $payment = [
            'user_id' => $user->id,
            'provider' => 'razorpay',
            'amount_minor' => 1000,
            'currency' => 'INR',
            'status' => 'CAPTURED',
        ];
        for ($index = 0; $index < 11; $index++) {
            PaymentTransaction::query()->create($payment);
        }
        $manual = PaymentTransaction::query()->create([...$payment, 'provider' => 'manual_gpay_qr']);
        $endpoint = '/api/admin/payment-transactions/recent';

        $this->actingAs($user, 'sanctum')->getJson($endpoint)->assertForbidden();
        $this->actingAs($this->admin(), 'sanctum')->getJson($endpoint)
            ->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('data.0.id', $manual->id);
        $this->getJson($endpoint.'?limit=12')->assertOk()->assertJsonCount(12, 'data');
        $this->getJson($endpoint.'?limit=101')->assertUnprocessable();
    }

    private function admin(): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Dashboard Admin',
            'email' => 'statistics-admin@example.test',
            'password' => 'test-password',
            'is_active' => true,
        ]);
    }
}
