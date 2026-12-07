<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    /**
     * Test successful login with valid credentials.
     */
    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::where('email', 'admin@osdp.gov.in')->first();

        $response = $this->post('/login', [
            'email' => 'admin@osdp.gov.in',
            'password' => 'Admin@12345',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Test login fails with invalid password.
     */
    public function test_user_cannot_login_with_invalid_password(): void
    {
        $response = $this->post('/login', [
            'email' => 'admin@osdp.gov.in',
            'password' => 'WrongPassword!',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    /**
     * Test inactive user cannot authenticate.
     */
    public function test_inactive_user_cannot_login(): void
    {
        $user = User::updateOrCreate(
            ['email' => 'inactive@osdp.gov.in'],
            [
                'name' => 'Inactive User',
                'password' => Hash::make('Admin@12345'),
                'is_active' => false,
            ]
        );

        $response = $this->post('/login', [
            'email' => 'inactive@osdp.gov.in',
            'password' => 'Admin@12345',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    /**
     * Test user can logout securely.
     */
    public function test_user_can_logout_securely(): void
    {
        $user = User::where('email', 'admin@osdp.gov.in')->first();

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('/login');
        $this->assertGuest();
    }

    /**
     * Test forgot password sends email notification without exposing reset token in response.
     */
    public function test_forgot_password_sends_email_without_exposing_token(): void
    {
        Notification::fake();

        $user = User::where('email', 'admin@osdp.gov.in')->first();

        $response = $this->post('/forgot-password', [
            'email' => $user->email,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertStringNotContainsString('/reset-password/', (string) session('status'));

        Notification::assertSentTo($user, ResetPassword::class);
    }

    /**
     * Test password reset token expires after 1 minute.
     */
    public function test_password_reset_token_expires_after_one_minute(): void
    {
        $user = User::where('email', 'admin@osdp.gov.in')->first();
        $token = 'test-reset-token-123456';

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => Carbon::now()->subMinutes(2)]
        );

        $response = $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewAdmin@12345',
            'password_confirmation' => 'NewAdmin@12345',
        ]);

        $response->assertSessionHasErrors('email');
    }
}
