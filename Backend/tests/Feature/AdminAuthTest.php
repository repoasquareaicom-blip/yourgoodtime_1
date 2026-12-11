<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use App\Models\AdminUser;
use App\Models\OtpRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withCredentials();
    }

    public function test_admin_sets_personal_pin_after_email_verification_and_logs_in_with_pin_alone(): void
    {
        $admin = $this->createAdmin();
        $previousToken = $admin->createToken('previous-session');
        Mail::fake();

        $this->postJson('/api/admin/auth/send-otp', ['email' => 'ADMIN@EXAMPLE.COM'])->assertOk();
        $mail = Mail::sent(OtpMail::class)->sole();
        $this->assertTrue($mail->hasTo($admin->email));
        $this->assertMatchesRegularExpression('/\A[0-9]{4}\z/', $mail->otp);
        $this->assertSame(OtpRecord::PURPOSE_ADMIN_PIN_SETUP, $mail->purpose);
        $this->assertNull($admin->fresh()->email_verified_at);

        $setupToken = $this->verifyOtp($admin, $mail->otp);
        $this->assertNotNull($admin->fresh()->email_verified_at);
        $this->assertNull($admin->fresh()->pin_hash);
        $this->postJson('/api/admin/auth/verify-otp', ['email' => $admin->email, 'otp' => $mail->otp])->assertUnprocessable();

        $cookie = $this->setPin($admin, $setupToken, '0123');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNotSame('0123', $admin->fresh()->pin_hash);
        $this->assertModelMissing($previousToken->accessToken);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/admin/auth/set-pin', [
            'email' => $admin->email, 'setup_token' => $setupToken, 'pin' => '4567',
        ])->assertGone();

        $this->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertUnprocessable();
        $response = $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/api/admin/auth/login', ['pin' => '0123'])
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id);

        $this->assertNotNull($admin->fresh()->last_login_at);
        $this->withToken($response->json('token'))->getJson('/api/admin/auth/me')->assertOk();
        $this->postJson('/api/admin/auth/logout')->assertOk();
        $this->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertOk();
    }

    public function test_only_active_admin_accounts_receive_and_can_verify_setup_codes(): void
    {
        $admin = $this->createAdmin();
        $admin->update(['is_active' => false]);
        $customer = User::factory()->create();
        $this->storeOtp($admin);
        Mail::fake();

        foreach ([$admin->email, $customer->email, 'unknown@example.com'] as $email) {
            $this->postJson('/api/admin/auth/send-otp', ['email' => $email])
                ->assertForbidden()
                ->assertJsonPath('message', 'Access denied. This email is not authorized for admin access.');
        }
        Mail::assertNothingSent();

        $this->postJson('/api/admin/auth/verify-otp', ['email' => $admin->email, 'otp' => '0123'])->assertUnprocessable();
        $this->postJson('/api/admin/auth/set-pin', [
            'email' => $customer->email, 'setup_token' => str_repeat('a', 64), 'pin' => '0123',
        ])->assertGone();
    }

    public function test_setup_grant_is_bound_to_the_verified_email_and_expires(): void
    {
        $admin = $this->createAdmin();
        $otherAdmin = $this->createAdmin('other@example.com');
        $this->storeOtp($admin);
        $setupToken = $this->verifyOtp($admin);

        $this->postJson('/api/admin/auth/set-pin', [
            'email' => $otherAdmin->email, 'setup_token' => $setupToken, 'pin' => '0123',
        ])->assertGone();
        $this->travel(6)->minutes();
        $this->postJson('/api/admin/auth/set-pin', [
            'email' => $admin->email, 'setup_token' => $setupToken, 'pin' => '0123',
        ])->assertGone();
        $this->assertNull($admin->fresh()->pin_hash);
    }

    public function test_pin_locks_after_five_failures_and_email_reset_rotates_the_browser_credential(): void
    {
        $admin = $this->createAdmin();
        $this->storeOtp($admin);
        $cookie = $this->setPin($admin, $this->verifyOtp($admin), '0123');

        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson('/api/admin/auth/login', ['pin' => '9999'])->assertUnprocessable();
        }
        $this->postJson('/api/admin/auth/login', ['pin' => '9999'])->assertStatus(423);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertStatus(423);

        $this->storeOtp($admin);
        $newCookie = $this->setPin($admin, $this->verifyOtp($admin), '5678');
        $this->postJson('/api/admin/auth/login', ['pin' => '5678'])->assertUnprocessable();
        $this->withUnencryptedCookie($newCookie->getName(), $newCookie->getValue());
        $this->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertUnprocessable();
        $this->postJson('/api/admin/auth/login', ['pin' => '5678'])->assertOk();

        $admin->update(['is_active' => false]);
        $this->postJson('/api/admin/auth/login', ['pin' => '5678'])->assertUnprocessable();
    }

    public function test_browser_credential_identifies_the_admin_when_pins_are_identical(): void
    {
        $first = $this->createAdmin();
        $second = $this->createAdmin('other@example.com');
        $this->storeOtp($first);
        $this->storeOtp($second);
        $firstCookie = $this->setPin($first, $this->verifyOtp($first), '0123');
        $secondCookie = $this->setPin($second, $this->verifyOtp($second), '0123');

        $this->withUnencryptedCookie($firstCookie->getName(), $firstCookie->getValue())
            ->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertJsonPath('user.id', $first->id);
        $this->withUnencryptedCookie($secondCookie->getName(), $secondCookie->getValue())
            ->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertJsonPath('user.id', $second->id);
    }

    public function test_https_frontend_can_use_host_only_browser_cookie(): void
    {
        config(['app.url' => 'https://api.yourgoodtime.in']);
        $admin = $this->createAdmin();
        $this->storeOtp($admin);

        $response = $this->withHeader('Origin', 'https://yourgoodtime.in')->postJson('/api/admin/auth/set-pin', [
            'email' => $admin->email, 'setup_token' => $this->verifyOtp($admin), 'pin' => '0123',
        ])->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://yourgoodtime.in')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $cookie = $response->getCookie('__Host-ygt_admin_browser', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertNull($cookie->getDomain());
        $this->assertSame('/', $cookie->getPath());

        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/api/admin/auth/login', ['pin' => '0123'])->assertOk();
    }

    public function test_public_and_expired_otps_cannot_authorize_admin_pin_setup(): void
    {
        $admin = $this->createAdmin();
        $this->storeOtp($admin, 'login');
        $this->postJson('/api/admin/auth/verify-otp', ['email' => $admin->email, 'otp' => '0123'])->assertUnprocessable();

        $this->storeOtp($admin)->update(['expires_at' => now()->subSecond()]);
        $this->postJson('/api/admin/auth/verify-otp', ['email' => $admin->email, 'otp' => '0123'])->assertUnprocessable();
        $this->postJson('/api/auth/send-otp', ['email' => $admin->email, 'purpose' => OtpRecord::PURPOSE_ADMIN_PIN_SETUP])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purpose');
    }

    private function createAdmin(string $email = 'admin@example.com'): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Test Admin', 'email' => $email, 'password' => 'old-password', 'is_active' => true,
        ]);
    }

    private function storeOtp(AdminUser $admin, string $purpose = OtpRecord::PURPOSE_ADMIN_PIN_SETUP): OtpRecord
    {
        return OtpRecord::query()->create([
            'email' => $admin->email, 'purpose' => $purpose, 'otp_hash' => Hash::make('0123'), 'expires_at' => now()->addMinutes(5),
        ]);
    }

    private function verifyOtp(AdminUser $admin, string $otp = '0123'): string
    {
        return $this->postJson('/api/admin/auth/verify-otp', ['email' => $admin->email, 'otp' => $otp])
            ->assertOk()->assertJsonMissingPath('token')->json('setup_token');
    }

    private function setPin(AdminUser $admin, string $setupToken, string $pin): Cookie
    {
        return $this->postJson('/api/admin/auth/set-pin', ['email' => $admin->email, 'setup_token' => $setupToken, 'pin' => $pin])
            ->assertOk()->assertJsonMissingPath('token')->getCookie('ygt_admin_browser', false);
    }
}
