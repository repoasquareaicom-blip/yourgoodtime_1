<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\PredictionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPromotionsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/admin/promotions/birthdays';

    public function test_upcoming_birthdays_are_admin_only_and_use_the_india_calendar(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 20:15:00', 'UTC'));
        $today = User::factory()->create(['name' => 'Sita']);
        $tomorrow = User::factory()->create(['name' => 'Priya']);
        $past = User::factory()->create();
        $nextMonth = User::factory()->create();
        $unverified = User::factory()->unverified()->create(['name' => 'Zoya']);
        $inactive = User::factory()->create(['is_active' => false]);

        $this->createProfile('1994-12-30', strtoupper($today->email));
        $this->createProfile('1990-12-31', $tomorrow->email);
        $this->createProfile('1987-12-29', $past->email);
        $this->createProfile('1992-01-01', $nextMonth->email);
        $this->createProfile('1991-12-31', $unverified->email);
        $this->createProfile('1994-12-30', $inactive->email);
        $this->createProfile('1994-12-30', 'profile-only@example.test');

        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $this->actingAs($today, 'sanctum')->getJson(self::ENDPOINT)->assertForbidden();
        $this->signInAdmin();

        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('from', '2026-12-01')
            ->assertJsonPath('recipients.total', 4)
            ->assertJsonPath('recipients.data.0.id', $past->id);
        $this->getJson(self::ENDPOINT.'?range=upcoming')->assertOk()
            ->assertJsonPath('today', '2026-12-30')
            ->assertJsonPath('from', '2026-12-30')
            ->assertJsonPath('to', '2026-12-31')
            ->assertJsonPath('recipients.total', 3)
            ->assertJsonPath('recipients.data.0.id', $today->id)
            ->assertJsonPath('recipients.data.1.id', $tomorrow->id)
            ->assertJsonPath('recipients.data.0.birthday', '2026-12-30')
            ->assertJsonMissingPath('recipients.data.0.date_of_birth');

        $this->getJson(self::ENDPOINT.'?range=today')->assertOk()->assertJsonPath('recipients.total', 1);
        $this->getJson(self::ENDPOINT.'?range=tomorrow')->assertOk()
            ->assertJsonPath('from', '2026-12-31')
            ->assertJsonPath('to', '2026-12-31')
            ->assertJsonPath('recipients.total', 2)
            ->assertJsonPath('recipients.data.0.id', $tomorrow->id)
            ->assertJsonPath('recipients.data.1.id', $unverified->id);
        $this->getJson(self::ENDPOINT.'?range=full-month')->assertOk()->assertJsonPath('recipients.data.0.id', $past->id);
        $this->getJson(self::ENDPOINT.'?search=PRIYA')->assertOk()->assertJsonPath('recipients.data.0.id', $tomorrow->id);
        $this->getJson(self::ENDPOINT.'?range=next-7-days')->assertOk()
            ->assertJsonPath('to', '2027-01-05')
            ->assertJsonPath('recipients.total', 4)
            ->assertJsonPath('recipients.data.3.id', $nextMonth->id);
    }

    public function test_custom_ranges_validate_dates_and_observe_leap_birthdays(): void
    {
        $this->travelTo(Carbon::parse('2026-01-01', 'Asia/Kolkata'));
        $customer = User::factory()->create();
        $this->createProfile('1996-02-29', $customer->email);
        $this->signInAdmin();

        $this->getJson(self::ENDPOINT.'?range=custom&from=2026-02-28&to=2026-02-27')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::ENDPOINT.'?range=custom&from=2026-02-28&to=2026-02-28')->assertOk()
            ->assertJsonPath('recipients.data.0.birthday', '2026-02-28');
        $this->getJson(self::ENDPOINT.'?range=custom&from=2028-02-28&to=2028-03-01')->assertOk()
            ->assertJsonPath('recipients.data.0.birthday', '2028-02-29');
    }

    private function createProfile(string $birthDate, string $email): void
    {
        PredictionRequest::query()->create([
            'request_uuid' => Str::uuid(),
            'email' => $email,
            'full_name' => 'Birth profile',
            'date_of_birth' => $birthDate,
            'time_of_birth' => '12:00',
            'place_of_birth' => 'Chennai',
            'latitude' => 13.0827,
            'longitude' => 80.2707,
            'birth_payload' => [],
        ]);
    }

    private function signInAdmin(): void
    {
        $this->actingAs(AdminUser::query()->create([
            'name' => 'Promotions Admin',
            'email' => 'promotions-admin@example.test',
            'password' => 'test-password',
            'is_active' => true,
        ]), 'sanctum');
    }
}
