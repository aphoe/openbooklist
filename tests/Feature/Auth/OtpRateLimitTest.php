<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\SendOTPNotification;
use Ichtrojan\Otp\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OtpRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    public function test_correct_otp_is_rejected_after_too_many_attempts(): void
    {
        $user = User::factory()->create();
        $otp = (new Otp)->generate($user->email, 'numeric', 6, 60)->token;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => 'wrong!']);
        }

        $this->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => $otp])
            ->assertSessionHasErrors(['otp' => 'Too many attempts. Please try again later.']);
    }

    public function test_otp_attempts_are_limited_per_email_across_ip_addresses(): void
    {
        $user = User::factory()->create();
        $otp = (new Otp)->generate($user->email, 'numeric', 6, 60)->token;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"])
                ->post(route('password.verify.otp'), ['email' => strtoupper($user->email), 'otp' => 'wrong!']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => $otp])
            ->assertSessionHasErrors(['otp' => 'Too many attempts. Please try again later.']);
    }

    public function test_otp_attempts_are_limited_by_the_session_email_rather_than_the_submitted_one(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"])
                ->withSession(['password_reset_email' => $user->email])
                ->post(route('password.verify.otp'), ['email' => "decoy{$attempt}@example.com", 'otp' => 'wrong!']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->post(route('password.verify.otp'), ['email' => 'decoy@example.com', 'otp' => 'wrong!'])
            ->assertSessionHasErrors(['otp' => 'Too many attempts. Please try again later.']);
    }

    public function test_registration_otp_attempts_are_limited(): void
    {
        $user = User::factory()->unverified()->create();
        $otp = (new Otp)->generate($user->email, 'numeric', 6, 60)->token;
        $this->withSession(['registration_email' => $user->email]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('verification.verify'), ['otp' => 'wrong!']);
        }

        $this->post(route('verification.verify'), ['otp' => $otp])
            ->assertSessionHasErrors(['otp' => 'Too many attempts. Please try again later.']);
        $this->assertGuest();
    }

    public function test_password_reset_code_requests_are_limited(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post(route('password.email'), ['email' => $user->email]);
        }

        $response->assertSessionHasErrors(['email' => 'Too many attempts. Please try again later.']);
        Notification::assertSentToTimes($user, SendOTPNotification::class, 5);
    }

    public function test_registration_code_resends_are_limited(): void
    {
        $user = User::factory()->unverified()->create();
        $this->withSession(['registration_email' => $user->email]);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post(route('verification.send'));
        }

        $response->assertSessionHasErrors(['email' => 'Too many attempts. Please try again later.']);
        Notification::assertSentToTimes($user, SendOTPNotification::class, 5);
    }

    public function test_password_reset_submissions_are_limited(): void
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post(route('password.store'), []);
        }

        $response->assertSessionHasErrors(['token' => 'Too many attempts. Please try again later.']);
    }

    public function test_malformed_email_is_rejected_by_validation(): void
    {
        $this->post(route('password.verify.otp'), ['email' => ['nested'], 'otp' => '123456'])
            ->assertSessionHasErrors('email');
    }
}
