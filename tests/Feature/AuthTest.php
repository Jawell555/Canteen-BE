<?php

namespace Tests\Feature;

use App\Mail\ForgotPasswordMail;
use App\Mail\RegistrationOtpMail;
use App\Models\EmailOtp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => $sentOtp,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'maria@example.com')
            ->assertJsonPath('data.user.phone_number', null)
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
            'phone_number' => null,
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

    public function test_customer_registration_requires_unique_valid_email(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register/send-otp', [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(200);

        $sentOtp = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$sentOtp) {
            $sentOtp = $mail->otp;

            return $mail->hasTo('maria@example.com');
        });

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Maria Santos',
            'email' => 'maria@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => $sentOtp,
        ])->assertStatus(201);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Maria Clone',
            'email' => 'MARIA@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'No Email',
            'email' => 'not-an-email',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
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

    public function test_customer_can_request_forgot_password_and_reset_password(): void
    {
        Mail::fake();

        User::create([
            'name' => 'Maria Santos',
            'email' => 'maria.reset@example.com',
            'password' => 'oldpass123',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $forgotResponse = $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/v1/auth/forgot-password', [
                'email' => 'maria.reset@example.com',
            ]);

        $forgotResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'maria.reset@example.com');

        $capturedResetUrl = null;
        Mail::assertSent(ForgotPasswordMail::class, function (ForgotPasswordMail $mail) use (&$capturedResetUrl) {
            $capturedResetUrl = $mail->resetUrl;

            return $mail->hasTo('maria.reset@example.com');
        });

        $this->assertNotNull($capturedResetUrl);
        $this->assertStringStartsWith('http://localhost:5173/reset-password?', $capturedResetUrl);

        parse_str((string) parse_url($capturedResetUrl, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['token'] ?? null);
        $this->assertSame('maria.reset@example.com', $query['email'] ?? null);

        $resetResponse = $this->postJson('/api/v1/auth/reset-password', [
            'token' => $query['token'],
            'email' => $query['email'],
            'password' => 'newpass456',
            'password_confirmation' => 'newpass456',
        ]);

        $resetResponse->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'maria.reset@example.com',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'maria.reset@example.com',
            'password' => 'oldpass123',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'maria.reset@example.com',
            'password' => 'newpass456',
        ])->assertStatus(200)->assertJsonPath('success', true);
    }

    public function test_forgot_password_rejects_unregistered_email(): void
    {
        Mail::fake();

        // H-04: Returns uniform generic 200 without revealing email existence
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'unknown@example.com',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        Mail::assertNothingSent();
    }

    public function test_reset_password_rejects_invalid_and_expired_tokens(): void
    {
        Mail::fake();

        User::create([
            'name' => 'Juan Cruz',
            'email' => 'juan.reset@example.com',
            'password' => 'oldpass123',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'juan.reset@example.com',
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'wrong-token-value',
            'email' => 'juan.reset@example.com',
            'password' => 'newpass456',
            'password_confirmation' => 'newpass456',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        DB::table('password_reset_tokens')
            ->where('email', 'juan.reset@example.com')
            ->update(['created_at' => now()->subMinutes(61)]);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'any-token',
            'email' => 'juan.reset@example.com',
            'password' => 'newpass456',
            'password_confirmation' => 'newpass456',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
