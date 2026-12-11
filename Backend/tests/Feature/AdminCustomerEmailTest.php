<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\PredictionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminCustomerEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_and_send_a_personalized_template_via_the_otp_transport(): void
    {
        $customer = User::factory()->create(['name' => 'Priya & Family']);
        $endpoint = "/api/admin/users/{$customer->id}/email";
        $provider = 'https://mail.example.test/v1.1/email';
        config([
            'services.otp_mail.system' => 'zeptoapi',
            'services.zeptomail_api.url' => $provider,
            'services.zeptomail_api.token' => 'test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([$provider => Http::response(['message' => 'OK'], 200)]);
        $this->signInAdmin();

        $draft = [
            'name' => 'Welcome',
            'subject' => 'Hello @username@',
            'body' => "Welcome, @username@.\nEmail: @email@",
            'body_styles' => [['start' => 9, 'end' => 21, 'color' => '#123456']],
        ];
        $templateId = $this->postJson('/api/admin/customer-email-templates', $draft)
            ->assertCreated()
            ->json('data.id');

        $options = $this->getJson($endpoint)->assertOk()
            ->assertJsonPath('data.recipient', $customer->email)
            ->assertJsonCount(1, 'data.senders')
            ->assertJsonPath('data.senders.0.email', 'support@yourgoodtime.in')
            ->assertJsonPath('data.templates.0.id', $templateId)
            ->assertJsonPath('data.templates.0.sender_id', null)
            ->assertJsonPath('data.templates.0.body_styles', $draft['body_styles'])
            ->assertJsonPath('data.templates.0.body', $draft['body']);

        $sent = $this->postJson($endpoint, [
            'sender_id' => $options->json('data.senders.0.id'),
            'recipient' => $customer->email,
            'subject' => $options->json('data.templates.0.subject'),
            'body' => $options->json('data.templates.0.body'),
            'body_styles' => $options->json('data.templates.0.body_styles'),
        ])->assertOk();

        $this->getJson('/api/admin/customer-email/sent/'.$sent->json('id'))
            ->assertOk()
            ->assertJsonPath('data.recipient_name', 'Priya & Family')
            ->assertJsonPath('data.admin_name', 'Support Admin')
            ->assertJsonPath('data.subject', 'Hello Priya & Family');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === $provider
            && $request->hasHeader('Authorization', 'Zoho-enczapikey test-token')
            && $request['from']['address'] === 'support@yourgoodtime.in'
            && $request['to'][0]['email_address']['address'] === $customer->email
            && $request['subject'] === 'Hello Priya & Family'
            && $request['textbody'] === "Welcome, Priya & Family.\nEmail: {$customer->email}"
            && str_contains($request['htmlbody'], '<span style="color:#123456">Priya &amp; Family.<br>'));
    }

    public function test_admin_can_send_free_text_through_the_local_otp_mailer(): void
    {
        $customer = User::factory()->create();
        $endpoint = "/api/admin/users/{$customer->id}/email";
        config(['services.otp_mail.system' => 'local', 'mail.default' => 'array']);
        $this->signInAdmin();
        $options = $this->getJson($endpoint)->assertOk();

        $this->postJson($endpoint, [
            'sender_id' => $options->json('data.senders.0.id'),
            'recipient' => $customer->email,
            'subject' => 'Your request',
            'body' => "Thanks!\nMira & the support team",
        ])->assertOk();

        $message = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('support@yourgoodtime.in', $message->getFrom()[0]->getAddress());
        $this->assertSame($customer->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Your request', $message->getSubject());
        $this->assertSame("Thanks!\nMira & the support team", $message->getTextBody());
    }

    public function test_send_requires_an_admin_and_valid_sender_recipient_and_placeholders(): void
    {
        Http::preventStrayRequests();
        $customer = User::factory()->create();
        $endpoint = "/api/admin/users/{$customer->id}/email";
        $draft = ['recipient' => $customer->email, 'subject' => 'Hello', 'body' => 'Message'];

        $this->postJson($endpoint, $draft)->assertUnauthorized();
        $this->actingAs($customer, 'sanctum')->postJson($endpoint, $draft)->assertForbidden();
        $this->signInAdmin();
        $options = $this->getJson($endpoint)->assertOk();
        $draft['sender_id'] = $options->json('data.senders.0.id');

        $this->postJson($endpoint, [...$draft, 'recipient' => 'other@example.test'])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient');
        $this->postJson($endpoint, [...$draft, 'sender_id' => 999])
            ->assertUnprocessable()->assertJsonValidationErrors('sender_id');
        $this->postJson($endpoint, [...$draft, 'template_id' => 999])
            ->assertUnprocessable()->assertJsonValidationErrors('template_id');
        $this->postJson($endpoint, [...$draft, 'body' => 'Hello @password@'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');

        Http::assertNothingSent();
    }

    public function test_admin_can_send_to_an_unregistered_address_and_search_sent_history(): void
    {
        config(['services.otp_mail.system' => 'local', 'mail.default' => 'array']);
        $this->signInAdmin();
        $options = $this->getJson('/api/admin/customer-email/options')
            ->assertOk()
            ->assertJsonPath('data.recipient', null)
            ->assertJsonPath('data.placeholders', [
                '@email@', '@username@', '@name@', '@phone_number@', '@country_code@', '@contact_number@', '@location@', '@dob@',
            ]);

        $draft = [
            'sender_id' => $options->json('data.senders.0.id'),
            'recipient' => 'visitor@example.test',
            'subject' => 'Follow-up for @email@',
            'body' => 'Thank you for contacting support.',
        ];

        $this->postJson('/api/admin/customer-email/send', [...$draft, 'recipient' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient');
        $this->postJson('/api/admin/customer-email/send', [...$draft, 'body' => 'Hello @username@'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');

        $sent = $this->postJson('/api/admin/customer-email/send', $draft)->assertOk();
        $id = $sent->json('id');
        $message = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($draft['recipient'], $message->getTo()[0]->getAddress());

        $this->getJson('/api/admin/customer-email/sent?search=Follow-up')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.body');
        $this->getJson('/api/admin/customer-email/sent?search=visitor%40example.test')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/customer-email/sent?search=%25')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/admin/customer-email/sent/{$id}")
            ->assertOk()
            ->assertJsonPath('data.recipient_name', null)
            ->assertJsonPath('data.recipient_email', $draft['recipient'])
            ->assertJsonPath('data.body', $draft['body']);

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->getJson('/api/admin/customer-email/sent')->assertForbidden();
        $this->getJson("/api/admin/customer-email/sent/{$id}")->assertForbidden();
        $this->postJson('/api/admin/customer-email/send', $draft)->assertForbidden();
    }

    public function test_provider_rejection_stays_out_of_sent_history(): void
    {
        $provider = 'https://mail.example.test/v1.1/email';
        config([
            'services.otp_mail.system' => 'zeptoapi',
            'services.zeptomail_api.url' => $provider,
            'services.zeptomail_api.token' => 'test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([$provider => Http::response(['message' => 'Rejected'], 400)]);
        $this->signInAdmin();

        $customer = User::factory()->create();
        $templateId = $this->postJson('/api/admin/customer-email-templates', [
            'name' => 'Follow-up', 'subject' => 'Follow-up', 'body' => 'Message',
        ])->assertCreated()->json('data.id');
        $sender = $this->getJson('/api/admin/customer-email/options')->json('data.senders.0.id');
        $this->postJson('/api/admin/customer-email/send', [
            'sender_id' => $sender,
            'template_id' => $templateId,
            'recipient' => $customer->email,
            'subject' => 'Follow-up',
            'body' => 'Message',
        ])->assertStatus(502);

        $this->getJson('/api/admin/customer-email/sent')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/users')->assertOk()->assertJsonPath('data.0.sent_email_templates', []);
    }

    public function test_user_list_shows_distinct_successfully_sent_template_names_for_each_customer(): void
    {
        config(['services.otp_mail.system' => 'local', 'mail.default' => 'array']);
        $this->signInAdmin();
        $customer = User::factory()->create();
        $otherCustomer = User::factory()->create();
        $sender = $this->getJson('/api/admin/customer-email/options')->assertOk()->json('data.senders.0.id');
        $welcome = $this->postJson('/api/admin/customer-email-templates', [
            'name' => 'Welcome', 'subject' => 'Hello @name@', 'body' => 'Thanks for joining.',
        ])->assertCreated()->json('data.id');
        $followUp = $this->postJson('/api/admin/customer-email-templates', [
            'name' => 'Follow-up', 'subject' => 'Follow-up', 'body' => 'Checking in.',
        ])->assertCreated()->json('data.id');

        $draft = [
            'sender_id' => $sender,
            'recipient' => $customer->email,
            'template_id' => $welcome,
            'subject' => 'A custom subject for @name@',
            'body' => 'Thanks for joining.',
        ];
        $this->postJson("/api/admin/users/{$customer->id}/email", $draft)->assertOk();
        $this->postJson('/api/admin/customer-email/send', $draft)->assertOk();
        $this->postJson('/api/admin/customer-email/send', [...$draft, 'template_id' => $followUp])->assertOk();
        $this->postJson('/api/admin/customer-email/send', [
            ...$draft, 'recipient' => $otherCustomer->email, 'template_id' => null, 'subject' => 'Welcome',
        ])->assertOk();
        $this->postJson('/api/admin/customer-email/send', [
            ...$draft, 'recipient' => 'external@example.test', 'template_id' => $welcome, 'subject' => 'Welcome',
        ])->assertOk();

        $customer->update(['email' => 'changed@example.test']);
        DB::table('customer_email_templates')->where('id', $welcome)->delete();
        $list = collect($this->getJson('/api/admin/users')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['Follow-up', 'Welcome'], $list[$customer->id]['sent_email_templates']);
        $this->assertSame([], $list[$otherCustomer->id]['sent_email_templates']);
    }

    public function test_template_remembers_an_available_sender_and_survives_sender_removal(): void
    {
        $this->signInAdmin();
        $senderId = DB::table('customer_email_senders')->insertGetId([
            'email' => 'customer@example.test',
            'name' => 'Customer Team',
        ]);
        $draft = ['name' => 'Follow-up', 'subject' => 'Your request', 'body' => 'Thanks for reaching out.'];

        $this->postJson('/api/admin/customer-email-templates', [...$draft, 'sender_id' => $senderId + 1])
            ->assertUnprocessable()->assertJsonValidationErrors('sender_id');
        $this->postJson('/api/admin/customer-email-templates', [...$draft, 'sender_id' => (string) $senderId])
            ->assertCreated();

        $this->getJson('/api/admin/customer-email/options')
            ->assertOk()->assertJsonPath('data.templates.0.sender_id', $senderId);

        $customer = User::factory()->create();
        $this->getJson("/api/admin/users/{$customer->id}/email")
            ->assertOk()->assertJsonPath('data.templates.0.sender_id', $senderId);

        DB::table('customer_email_senders')->where('id', $senderId)->delete();
        $this->getJson('/api/admin/customer-email/options')->assertOk()
            ->assertJsonPath('data.templates.0.name', $draft['name'])
            ->assertJsonPath('data.templates.0.sender_id', null);
    }

    public function test_formatted_template_round_trips_and_personalized_email_includes_html_and_text(): void
    {
        $customer = User::factory()->create(['name' => 'Priya & Family']);
        $this->signInAdmin();
        config(['services.otp_mail.system' => 'local', 'mail.default' => 'array']);
        $endpoint = "/api/admin/users/{$customer->id}/email";
        $styles = [
            ['start' => 2, 'end' => 12, 'bold' => true, 'size' => 24, 'color' => '#234567'],
            ['start' => 13, 'end' => 17, 'italic' => true],
        ];
        $draft = [
            'name' => 'Styled welcome',
            'subject' => 'Hello @username@',
            'body' => "👋 @username@\nA&B.",
            'body_styles' => $styles,
        ];

        $this->postJson('/api/admin/customer-email-templates', [
            ...$draft,
            'body_styles' => [['start' => 2, 'end' => 12, 'color' => 'navy']],
        ])->assertUnprocessable()->assertJsonValidationErrors('body_styles.0.color');

        $this->postJson('/api/admin/customer-email-templates', $draft)
            ->assertCreated()->assertJsonPath('data.body_styles', $styles);

        $options = $this->getJson($endpoint)->assertOk()
            ->assertJsonPath('data.templates.0.body_styles', $styles);

        $sent = $this->postJson($endpoint, [
            ...$options->json('data.templates.0'),
            'sender_id' => $options->json('data.senders.0.id'),
            'recipient' => $customer->email,
        ])->assertOk();

        $email = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame("👋 Priya & Family\nA&B.", $email->getTextBody());
        $this->assertStringContainsString('<span style="font-weight:bold;font-size:24px;color:#234567">Priya &amp; Family</span>', $email->getHtmlBody());
        $this->assertStringContainsString('<span style="font-style:italic">A&amp;B.</span>', $email->getHtmlBody());

        $this->getJson('/api/admin/customer-email/sent/'.$sent->json('id'))
            ->assertOk()
            ->assertJsonPath('data.body_styles.0.end', 16)
            ->assertJsonPath('data.body_styles.1.start', 17);
    }

    public function test_admin_can_update_existing_template_formatting_in_place(): void
    {
        $this->signInAdmin();
        $draft = ['name' => 'Welcome', 'subject' => 'Welcome', 'body' => 'Hello @username@'];
        $id = $this->postJson('/api/admin/customer-email-templates', $draft)->assertCreated()->json('data.id');
        $styles = [['start' => 6, 'end' => 16, 'bold' => true, 'color' => '#234567']];
        $endpoint = "/api/admin/customer-email-templates/{$id}";

        $this->postJson('/api/admin/customer-email-templates', [...$draft, 'body_styles' => $styles])
            ->assertUnprocessable()->assertJsonValidationErrors('name')
            ->assertJsonPath('existing_template.id', $id)
            ->assertJsonPath('existing_template.name', $draft['name']);
        $this->getJson('/api/admin/customer-email/options')->assertOk()
            ->assertJsonPath('data.templates.0.body_styles', []);

        $this->putJson($endpoint, [...$draft, 'body_styles' => $styles])->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.body_styles', $styles);
        $this->getJson('/api/admin/customer-email/options')->assertOk()
            ->assertJsonCount(1, 'data.templates')
            ->assertJsonPath('data.templates.0.body_styles', $styles);

        $this->putJson($endpoint, [...$draft, 'body_styles' => [['start' => 6, 'end' => 30, 'bold' => true]]])
            ->assertUnprocessable()->assertJsonValidationErrors('body_styles');
        $this->getJson('/api/admin/customer-email/options')->assertOk()
            ->assertJsonPath('data.templates.0.body_styles', $styles);

        $this->actingAs(User::factory()->create(), 'sanctum')->putJson($endpoint, $draft)->assertForbidden();
    }

    public function test_compose_can_personalize_with_contact_and_birth_details_for_a_registered_address(): void
    {
        config(['services.otp_mail.system' => 'local', 'mail.default' => 'array']);
        $this->signInAdmin();
        $customer = User::factory()->create([
            'name' => 'Priya',
            'email' => 'priya@example.test',
            'phone_number' => '5550101234',
            'phone_e164' => '+15550101234',
        ]);
        $options = $this->getJson('/api/admin/customer-email/options')->assertOk();
        $draft = [
            'sender_id' => $options->json('data.senders.0.id'),
            'recipient' => 'PRIYA@example.test',
            'subject' => 'Hello @name@',
            'body' => '@location@ | @contact_number@ | @dob@',
        ];

        $endpoint = '/api/admin/customer-email/send';
        $this->postJson($endpoint, $draft)->assertUnprocessable()->assertJsonValidationErrors('body');
        $profile = [
            'request_uuid' => (string) Str::uuid(),
            'email' => $customer->email,
            'full_name' => $customer->name,
            'date_of_birth' => '1990-04-05',
            'time_of_birth' => '10:30',
            'place_of_birth' => 'Chennai',
            'latitude' => 13.0827,
            'longitude' => 80.2707,
            'birth_payload' => [],
            'raw_astrology_response' => [],
            'normalized_astrology_data' => [],
            'status' => 'completed',
            'completed_at' => now(),
        ];
        PredictionRequest::query()->create($profile);
        PredictionRequest::query()->create([
            ...$profile,
            'request_uuid' => (string) Str::uuid(),
            'email' => 'other@example.test',
            'place_of_birth' => 'Mumbai',
            'completed_at' => now()->addMinute(),
        ]);

        $sent = $this->postJson($endpoint, $draft)->assertOk();
        $message = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($customer->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Hello Priya', $message->getSubject());
        $this->assertSame('Chennai | +15550101234 | 1990-04-05', $message->getTextBody());
        $this->getJson('/api/admin/customer-email/sent/'.$sent->json('id'))
            ->assertOk()->assertJsonPath('data.recipient_name', 'Priya');
    }

    private function signInAdmin(): void
    {
        $admin = AdminUser::query()->create([
            'name' => 'Support Admin',
            'email' => 'support-admin@example.test',
            'password' => 'test-password',
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum');
    }
}
