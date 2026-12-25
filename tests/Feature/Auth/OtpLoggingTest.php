<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\SendOTPNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OtpLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        Event::fake([MessageLogged::class]);
    }

    public function test_password_reset_does_not_log_the_otp(): void
    {
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, SendOTPNotification::class);
        Event::assertNotDispatched(MessageLogged::class);
    }

    public function test_registration_does_not_log_the_otp(): void
    {
        config(['project.multi_user' => true]);

        $this->post(route('register'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'terms' => true,
        ]);

        Notification::assertSentTo(User::where('email', 'ada@example.com')->firstOrFail(), SendOTPNotification::class);
        Event::assertNotDispatched(MessageLogged::class);
    }

    public function test_registration_resend_does_not_log_the_otp(): void
    {
        $user = User::factory()->unverified()->create();

        $this->withSession(['registration_email' => $user->email])->post(route('verification.send'));

        Notification::assertSentTo($user, SendOTPNotification::class);
        Event::assertNotDispatched(MessageLogged::class);
    }
}
