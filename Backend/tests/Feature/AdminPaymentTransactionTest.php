<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\AstrologerAppointment;
use App\Models\PaymentEvent;
use App\Models\PaymentTransaction;
use App\Models\PredictionEntitlement;
use App\Models\PredictionProduct;
use App\Models\PredictionRequest;
use App\Models\PredictionResult;
use App\Models\TempleRemedyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as RazorpayRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPaymentTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const REPORT = '/api/admin/payment-transactions';

    public function test_regular_users_cannot_view_the_report_or_transaction(): void
    {
        $user = User::factory()->create();
        $payment = $this->payment($user);
        $this->getJson(self::REPORT)->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->getJson(self::REPORT)->assertForbidden();
        $this->getJson(self::REPORT.'/'.$payment->id)->assertForbidden();
    }

    public function test_historical_failures_include_unlinked_webhooks_for_the_same_order(): void
    {
        Http::fake();
        $payment = $this->payment(User::factory()->create(), ['provider_order_id' => 'order_history']);
        $entity = [
            'id' => 'pay_first',
            'order_id' => 'order_history',
            'method' => 'upi',
            'amount' => 149900,
            'currency' => 'INR',
            'status' => 'failed',
            'error_code' => 'BAD_REQUEST_ERROR',
            'error_description' => 'Payment was declined by the bank.',
            'error_source' => 'bank',
            'error_step' => 'payment_authorization',
            'error_reason' => 'bank_declined',
            'created_at' => 1796704200,
            'contact' => 'private-contact',
        ];
        $this->failedEvent($entity, $payment);
        $this->failedEvent(array_replace($entity, ['id' => 'pay_unlinked', 'error_description' => null]));
        $this->failedEvent(array_replace($entity, ['id' => 'pay_other', 'order_id' => 'order_other']));

        $this->actingAs($this->admin(), 'sanctum')->getJson(self::REPORT.'/'.$payment->id)
            ->assertOk()
            ->assertJsonCount(2, 'data.events')
            ->assertJsonFragment(['payment' => [
                ...array_diff_key($entity, ['contact' => true, 'created_at' => true]),
                'created_at' => '2026-12-08T04:30:00.000000Z',
            ]])
            ->assertJsonPath('data.events.0.signature_verified', true)
            ->assertJsonPath('data.events.0.processing_status', 'PROCESSED')
            ->assertJsonPath('data.events.1.payment.id', 'pay_unlinked')
            ->assertJsonMissingPath('data.events.1.payment.error_description')
            ->assertJsonMissingPath('data.events.0.payload');
        Http::assertNothingSent();
    }

    public function test_identical_failed_webhook_deliveries_leave_distinct_payment_attempts_visible(): void
    {
        config(['services.razorpay.webhook_secret' => 'test-webhook-secret']);
        $payment = $this->payment(User::factory()->create(), ['provider_order_id' => 'order_webhooks', 'status' => 'PENDING']);

        foreach (['pay_first', 'pay_first', 'pay_second'] as $id) {
            $payload = [
                'event' => 'payment.failed',
                'payload' => ['payment' => ['entity' => [
                    'id' => $id,
                    'order_id' => $payment->provider_order_id,
                    'status' => 'failed',
                    'error_description' => 'Declined.',
                ]]],
            ];
            $this->postJson('/api/webhooks/razorpay', $payload, [
                'X-Razorpay-Signature' => hash_hmac('sha256', json_encode($payload), 'test-webhook-secret'),
                'X-Razorpay-Event-Id' => 'evt_'.$id,
            ])->assertOk();
        }

        $this->assertDatabaseCount('payment_events', 2);
        $this->actingAs($this->admin(), 'sanctum')->getJson(self::REPORT.'/'.$payment->id)
            ->assertOk()
            ->assertJsonPath('data.events.0.payment.id', 'pay_first')
            ->assertJsonPath('data.events.1.payment.id', 'pay_second');
    }

    public function test_refresh_uses_the_selected_order_and_performs_no_database_writes(): void
    {
        config(['services.razorpay.key_id' => 'test-key', 'services.razorpay.key_secret' => 'test-secret']);
        $payment = $this->payment(User::factory()->create(), ['provider_order_id' => 'order_refresh', 'status' => 'FAILED']);
        $token = $this->admin()->createToken('payment-refresh');
        $url = 'https://api.razorpay.com/v1/orders/order_refresh/payments';
        $entity = ['order_id' => 'order_refresh', 'amount' => 10000, 'currency' => 'INR', 'method' => 'card'];
        $failed = [...$entity, 'id' => 'pay_failed', 'status' => 'failed', 'error_description' => 'The bank declined this payment.'];
        Http::preventStrayRequests();
        Http::fake([$url => Http::response(['items' => [
            [...$entity, 'id' => 'pay_captured', 'status' => 'captured', 'email' => 'private@example.test'],
            $failed,
            $failed,
            [...$entity, 'id' => 'pay_pending', 'status' => 'authorized'],
        ]])]);

        $this->getJson(self::REPORT.'/'.$payment->id.'/refresh-status')->assertUnauthorized();
        DB::enableQueryLog();
        try {
            $this->withToken($token->plainTextToken)
                ->getJson(self::REPORT.'/'.$payment->id.'/refresh-status?order_id=order_other')
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonCount(3, 'data.attempts')
                ->assertJsonPath('data.attempts.0.status', 'captured')
                ->assertJsonPath('data.attempts.1.error_description', $failed['error_description'])
                ->assertJsonPath('data.attempts.2.status', 'authorized')
                ->assertJsonStructure(['data' => ['refreshed_at']])
                ->assertJsonMissingPath('data.attempts.0.email');
            $writes = array_filter(DB::getQueryLog(), fn (array $query): bool => ! preg_match('/^select\b/i', ltrim($query['query'])));
            $this->assertSame([], $writes);
        } finally {
            DB::disableQueryLog();
        }
        $this->assertNull($token->accessToken->fresh()->last_used_at);
        $this->assertSame('FAILED', $payment->fresh()->status);
        $this->assertDatabaseCount('payment_events', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn (RazorpayRequest $request): bool => $request->method() === 'GET'
            && $request->url() === $url
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-key:test-secret')));
    }

    public function test_refresh_requires_admin_and_a_razorpay_order(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $missingOrder = $this->payment($user);
        $manual = $this->payment($user, ['provider' => 'manual_qr']);
        $this->withToken($user->createToken('customer')->plainTextToken)
            ->getJson(self::REPORT.'/'.$missingOrder->id.'/refresh-status')->assertForbidden();

        $this->actingAs($this->admin(), 'sanctum-read-only');
        $this->getJson(self::REPORT.'/'.$missingOrder->id.'/refresh-status')->assertUnprocessable();
        $this->getJson(self::REPORT.'/'.$manual->id.'/refresh-status')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_refresh_returns_a_safe_api_error(): void
    {
        config(['services.razorpay.key_id' => 'test-key', 'services.razorpay.key_secret' => 'test-secret']);
        $payment = $this->payment(User::factory()->create(), ['provider_order_id' => 'order_refresh_error']);
        Http::fake(['https://api.razorpay.com/*' => Http::response(['error' => ['description' => 'private upstream detail']], 429)]);

        $this->actingAs($this->admin(), 'sanctum-read-only')
            ->getJson(self::REPORT.'/'.$payment->id.'/refresh-status')
            ->assertStatus(502)
            ->assertJsonPath('message', 'Razorpay is limiting requests. Wait a moment and try again.')
            ->assertDontSee('private upstream detail');
    }

    public function test_checkout_activity_is_owner_scoped_and_a_dismissal_preserves_the_payment_status(): void
    {
        $user = User::factory()->create();
        $untracked = $this->payment($user, ['status' => 'PENDING', 'provider_order_id' => 'order_untracked']);
        $payment = $this->payment($user, ['status' => 'PENDING', 'provider_order_id' => 'order_checkout']);
        $url = '/api/payments/razorpay/checkout-activity';
        $activity = ['razorpay_order_id' => 'order_checkout', 'event' => 'checkout.opened'];

        $this->postJson($url, $activity)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson($url, $activity)->assertNotFound();
        $this->actingAs($user, 'sanctum')
            ->postJson($url, array_replace($activity, ['event' => 'payment.captured']))->assertUnprocessable();
        $this->postJson($url, $activity)->assertNoContent();

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson(self::REPORT.'?status=CHECKOUT_OPENED')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $payment->id);

        $this->actingAs($user, 'sanctum');
        $dismissal = array_replace($activity, ['event' => 'checkout.dismissed']);
        $this->postJson($url, $dismissal)->assertNoContent();
        $this->postJson($url, $dismissal)->assertNoContent();
        $this->assertSame('PENDING', $payment->refresh()->status);
        $this->assertNull($payment->paid_at);

        $this->actingAs($admin, 'sanctum')->getJson(self::REPORT.'?status=CHECKOUT_DISMISSED')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $payment->id);
        $this->getJson(self::REPORT.'?status=PENDING')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $untracked->id);
        $this->getJson(self::REPORT.'/'.$payment->id)->assertOk()
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.report_status', 'CHECKOUT_DISMISSED')
            ->assertJsonCount(2, 'data.events')
            ->assertJsonPath('data.events.0.event_type', 'checkout.opened')
            ->assertJsonPath('data.events.1.event_type', 'checkout.dismissed')
            ->assertJsonPath('data.events.1.signature_verified', false);

        $payment->update(['status' => 'CAPTURED', 'paid_at' => now()]);
        $this->getJson(self::REPORT.'/'.$payment->id)->assertOk()
            ->assertJsonPath('data.report_status', 'CAPTURED')
            ->assertJsonCount(2, 'data.events');
        $this->getJson(self::REPORT.'?status=CHECKOUT_DISMISSED')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_report_filters_razorpay_payments_and_shows_appointment_and_remedy_progress(): void
    {
        $user = User::factory()->create(['phone_e164' => '+919876543210']);
        $appointment = AstrologerAppointment::query()->create([
            'user_id' => $user->id,
            'appointment_number' => 'APPT-001',
            'preferred_date' => now()->addDay()->toDateString(),
            'preferred_time' => '10:30',
            'duration_minutes' => 20,
            'status' => 'slot_fixed',
            'payment_status' => 'PAID',
            'confirmed_start_at' => now()->addDay(),
            'meeting_link' => 'https://example.test/private-meeting',
        ]);
        $remedy = TempleRemedyRequest::query()->create([
            'user_id' => $user->id,
            'problem_text' => 'Request details',
            'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'submitted_at' => now(),
            'completed_at' => now(),
            'remedy_file_path' => 'private/remedy-file.pdf',
        ]);
        $talkPayment = $this->payment($user, [
            'astrologer_appointment_id' => $appointment->id,
            'provider_payment_id' => 'pay_talk',
        ]);
        $appointment->update(['payment_transaction_id' => $talkPayment->id]);
        $remedyPayment = $this->payment($user, ['temple_remedy_request_id' => $remedy->id]);
        $manual = $this->payment($user, ['provider' => 'manual_qr']);
        $this->payment(User::factory()->create());

        $this->actingAs($this->admin(), 'sanctum');
        $this->getJson(self::REPORT.'?user_id='.$user->id)
            ->assertOk()
            ->assertJsonPath('pagination.total', 2);
        $this->getJson(self::REPORT.'?'.http_build_query([
            'search' => $user->phone_e164,
            'service' => 'appointment',
            'status' => 'CAPTURED',
            'from' => $talkPayment->created_at->toDateString(),
            'to' => $talkPayment->created_at->toDateString(),
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $talkPayment->id)
            ->assertJsonPath('data.0.fulfillment.linked_transaction_id', $talkPayment->id)
            ->assertJsonPath('data.0.fulfillment.has_meeting_link', true)
            ->assertJsonMissingPath('data.0.fulfillment.meeting_link');
        $this->getJson(self::REPORT.'?search=pay_talk')
            ->assertOk()
            ->assertJsonPath('data.0.id', $talkPayment->id);
        $this->getJson(self::REPORT.'/'.$remedyPayment->id)
            ->assertOk()
            ->assertJsonPath('data.service', 'temple_remedy')
            ->assertJsonPath('data.fulfillment.status', 'COMPLETED')
            ->assertJsonPath('data.fulfillment.has_remedy', true)
            ->assertJsonMissingPath('data.fulfillment.remedy_file_path');
        $this->getJson(self::REPORT.'/'.$manual->id)->assertNotFound();

        $talkPayment->update(['metadata' => ['payment_for' => 'astrologer_appointment', 'appointment_number' => $appointment->appointment_number]]);
        $appointment->delete();
        $this->getJson(self::REPORT.'?service=appointment')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.service', 'appointment')
            ->assertJsonPath('data.0.fulfillment.number', 'APPT-001')
            ->assertJsonPath('data.0.fulfillment.id', null);
    }

    public function test_prediction_report_distinguishes_active_access_from_a_watchable_result(): void
    {
        $user = User::factory()->create();
        $request = PredictionRequest::query()->create([
            'request_uuid' => (string) Str::uuid(),
            'prediction_type' => 'past',
            'status' => 'completed',
            'full_name' => $user->name,
            'email' => $user->email,
            'date_of_birth' => '1990-01-01',
            'time_of_birth' => '10:30',
            'place_of_birth' => 'Chennai',
            'timezone' => 'Asia/Kolkata',
            'latitude' => 13.08,
            'longitude' => 80.27,
            'birth_payload' => [],
            'submitted_at' => now(),
        ]);
        $product = PredictionProduct::query()->create([
            'code' => 'report-test',
            'name' => 'Future Prediction',
            'prediction_type' => 'future',
            'price_inclusive_tax_minor' => 10000,
        ]);
        $payment = $this->payment($user, [
            'prediction_request_id' => $request->id,
            'product_id' => $product->id,
            'provider_order_id' => 'order_future',
            'provider_signature' => 'private-signature',
        ]);
        $year = now('Asia/Kolkata')->year + 1;
        $entitlement = PredictionEntitlement::query()->create([
            'payment_transaction_id' => $payment->id,
            'user_id' => $user->id,
            'prediction_request_id' => $request->id,
            'product_id' => $product->id,
            'prediction_type' => 'future',
            'status' => 'ACTIVE',
            'access_start_year' => $year,
            'access_end_year' => $year,
            'starts_at' => now(),
            'expires_at' => now()->addYear()->endOfYear(),
        ]);
        PaymentEvent::query()->create([
            'provider' => 'razorpay',
            'event_hash' => hash('sha256', 'capture'),
            'payment_transaction_id' => $payment->id,
            'event_type' => 'payment.captured',
            'signature_verified' => true,
            'processing_status' => 'PROCESSED',
            'payload' => ['contact' => 'private-payload'],
            'processed_at' => now(),
        ]);
        PaymentEvent::query()->create([
            'provider' => 'razorpay',
            'event_hash' => hash('sha256', 'verification-failed'),
            'event_type' => 'checkout.verification_failed',
            'signature_verified' => false,
            'processing_status' => 'FAILED',
            'payload' => ['razorpay_order_id' => 'order_future'],
        ]);

        $url = self::REPORT.'/'.$payment->id;
        $this->actingAs($this->admin(), 'sanctum')->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.status', 'CAPTURED')
            ->assertJsonPath('data.fulfillment.entitlement_id', $entitlement->id)
            ->assertJsonPath('data.fulfillment.account_visible', true)
            ->assertJsonPath('data.fulfillment.result_id', null)
            ->assertJsonPath('data.fulfillment.watch_ready', false)
            ->assertJsonCount(2, 'data.events')
            ->assertJsonPath('data.events.0.event_type', 'payment.captured')
            ->assertJsonPath('data.events.1.event_type', 'checkout.verification_failed')
            ->assertJsonMissingPath('data.events.0.payload')
            ->assertJsonMissingPath('data.provider_signature');

        $result = PredictionResult::query()->create([
            'prediction_entitlement_id' => $entitlement->id,
            'prediction_request_id' => $request->id,
            'prediction_type' => 'future',
            'status' => 'failed',
            'result_payload' => [],
        ]);
        $this->getJson($url)
            ->assertJsonPath('data.fulfillment.result_status', 'failed')
            ->assertJsonPath('data.fulfillment.watch_ready', false);
        $result->update([
            'status' => 'completed',
            'result_payload' => ['prediction_videos' => [['video_ids' => ['F001']]]],
        ]);
        $this->getJson($url)
            ->assertJsonPath('data.fulfillment.watch_ready', true)
            ->assertJsonMissingPath('data.fulfillment.result_payload');
    }

    private function failedEvent(array $entity, ?PaymentTransaction $payment = null): void
    {
        PaymentEvent::query()->create([
            'provider' => 'razorpay',
            'event_hash' => hash('sha256', $entity['id']),
            'payment_transaction_id' => $payment?->id,
            'event_type' => 'payment.failed',
            'signature_verified' => true,
            'processing_status' => 'PROCESSED',
            'payload' => ['payload' => ['payment' => ['entity' => $entity]]],
        ]);
    }

    private function admin(): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Admin',
            'email' => 'payments-admin@example.test',
            'password' => Hash::make('test-password'),
            'is_active' => true,
        ]);
    }

    private function payment(User $user, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::query()->create(array_replace([
            'user_id' => $user->id,
            'provider' => 'razorpay',
            'status' => 'CAPTURED',
            'amount_minor' => 10000,
            'currency' => 'INR',
        ], $overrides));
    }
}
