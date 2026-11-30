<?php

namespace Tests\Feature;

use App\Mail\RegistrationOtpMail;
use App\Models\EmailOtp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register_successfully_with_email_otp(): void
    {
        Mail::fake();

        $otpResponse = $this->postJson('/api/v1/auth/register/send-otp', [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'phone_number' => '09987654321',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $otpResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'maria@example.com');

        $sentOtp = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$sentOtp) {
            $sentOtp = $mail->otp;

            return $mail->hasTo('maria@example.com');
        });

        $this->assertNotNull($sentOtp);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $sentOtp);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'phone_number' => '09987654321',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => $sentOtp,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'maria@example.com')
            ->assertJsonPath('data.user.role', 'customer')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'uuid', 'name', 'email', 'phone_number', 'role', 'is_active'],
                    'token',
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'maria@example.com',
            'role' => 'customer',
        ]);
        $this->assertDatabaseMissing('email_otps', [
            'email' => 'maria@example.com',
        ]);
    }

    public function test_registration_rejects_invalid_and_expired_otp(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register/send-otp', [
            'name' => 'Juan Cruz',
            'email' => 'juan@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Juan Cruz',
            'email' => 'juan@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => '000000',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        EmailOtp::where('email', 'juan@example.com')->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Juan Cruz',
            'email' => 'juan@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['email' => 'juan@example.com']);
    }

    public function test_send_otp_enforces_resend_cooldown(): void
    {
        Mail::fake();

        $payload = [
            'name' => 'Ana Reyes',
            'email' => 'ana@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ];

        $this->postJson('/api/v1/auth/register/send-otp', $payload)->assertStatus(200);
        $this->postJson('/api/v1/auth/register/send-otp', $payload)->assertStatus(429);
    }

    public function test_user_can_login_and_retrieve_profile(): void
    {
        $user = User::create([
            'name' => 'Staff Member',
            'email' => 'staff@canteen.local',
            'password' => 'staffpass123',
            'role' => 'staff',
            'is_active' => true,
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@canteen.local',
            'password' => 'staffpass123',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', 'staff');

        $token = $loginResponse->json('data.token');

        $meResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'staff@canteen.local');
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::create([
            'name' => 'Deactivated User',
            'email' => 'inactive@canteen.local',
            'password' => 'password123',
            'role' => 'customer',
            'is_active' => false,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'inactive@canteen.local',
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }
}
