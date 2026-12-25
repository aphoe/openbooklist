<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\Auth\PasswordChangedNotification;
use App\Notifications\Auth\SendOTPNotification;
use App\Repositories\UserRepository;
use Ichtrojan\Otp\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'NewPassword123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    public function test_user_can_reset_password_after_verifying_otp(): void
    {
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.verify.form'));

        $otp = null;
        Notification::assertSentTo($user, SendOTPNotification::class, function (SendOTPNotification $notification) use (&$otp): bool {
            $otp = $notification->otp;

            return true;
        });

        $this->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => $otp])
            ->assertRedirect(route('password.reset', ['token' => $otp]));

        $this->get(route('password.reset', ['token' => $otp]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ResetPassword')
                ->where('email', $user->email)
                ->where('token', $otp)
            );

        $this->submitNewPassword($user->email, $otp)->assertRedirect(route('login'));

        $this->assertPasswordWasReset($user);
        Notification::assertSentTo($user, PasswordChangedNotification::class);
    }

    public function test_password_cannot_be_reset_from_a_fresh_session(): void
    {
        $user = User::factory()->create();

        $this->submitNewPassword($user->email, '000000')->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($user);
    }

    public function test_password_cannot_be_reset_when_otp_was_requested_but_not_verified(): void
    {
        $user = User::factory()->create();
        $this->post(route('password.email'), ['email' => $user->email]);

        $this->submitNewPassword($user->email, '000000')->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($user);
    }

    public function test_password_cannot_be_reset_after_an_incorrect_otp(): void
    {
        $user = User::factory()->create();
        $otp = $this->generateOtp($user);
        $incorrectOtp = $otp === '000000' ? '111111' : '000000';

        $this->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => $incorrectOtp])
            ->assertSessionHasErrors('otp');
        $this->submitNewPassword($user->email, $incorrectOtp)->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($user);
    }

    public function test_verified_otp_cannot_reset_another_users_password(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $otp = $this->verifyOtp($attacker);

        $this->submitNewPassword($victim->email, $otp)->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($victim);
        $this->assertPasswordWasNotReset($attacker);
    }

    public function test_verified_otp_cannot_be_reused_by_requesting_a_code_for_another_user(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $otp = $this->verifyOtp($attacker);
        $this->post(route('password.email'), ['email' => $victim->email]);

        $this->submitNewPassword($victim->email, $otp)->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($victim);
    }

    public function test_password_cannot_be_reset_with_a_different_token_than_the_verified_one(): void
    {
        $user = User::factory()->create();
        $otp = $this->verifyOtp($user);

        $this->submitNewPassword($user->email, $otp === '000000' ? '111111' : '000000')
            ->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($user);
    }

    public function test_otp_verification_expires_after_fifteen_minutes(): void
    {
        $user = User::factory()->create();
        $otp = $this->verifyOtp($user);

        $this->travel(16)->minutes();

        $this->submitNewPassword($user->email, $otp)->assertSessionHasErrors('token');

        $this->assertPasswordWasNotReset($user);
    }

    public function test_otp_verification_can_only_be_used_once(): void
    {
        $user = User::factory()->create();
        $otp = $this->verifyOtp($user);
        $this->submitNewPassword($user->email, $otp)->assertRedirect(route('login'));

        $this->submitNewPassword($user->email, $otp, 'AnotherPassword123!')->assertSessionHasErrors('token');

        $this->assertPasswordWasReset($user);
    }

    public function test_validation_errors_do_not_discard_the_otp_verification(): void
    {
        $user = User::factory()->create();
        $otp = $this->verifyOtp($user);

        $this->submitNewPassword($user->email, $otp, 'short')->assertSessionHasErrors('password');
        $this->submitNewPassword($user->email, $otp)->assertRedirect(route('login'));

        $this->assertPasswordWasReset($user);
    }

    public function test_reset_form_is_not_shown_before_otp_is_verified(): void
    {
        $user = User::factory()->create();
        $this->post(route('password.email'), ['email' => $user->email]);

        $this->get(route('password.reset', ['token' => '000000']))
            ->assertRedirect(route('password.request'));
    }

    public function test_password_reset_revokes_only_the_users_api_tokens(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $user->createToken('extension');
        $otherUser->createToken('extension');

        $this->submitNewPassword($user->email, $this->verifyOtp($user))->assertRedirect(route('login'));

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $otherUser->tokens()->count());
    }

    public function test_password_reset_rotates_the_remember_token(): void
    {
        $user = User::factory()->create();

        $this->submitNewPassword($user->email, $this->verifyOtp($user))->assertRedirect(route('login'));

        $this->assertNotSame($user->remember_token, $user->fresh()->remember_token);
    }

    public function test_password_reset_ends_existing_sessions(): void
    {
        $user = User::factory()->create();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
        $this->get(route('dashboard'))->assertOk();

        app(UserRepository::class)->resetPassword($user->fresh(), self::NEW_PASSWORD);
        Auth::forgetGuards();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_changing_password_in_settings_keeps_the_current_session(): void
    {
        $user = User::factory()->create();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
        $this->get(route('dashboard'))->assertOk();

        $this->put(route('settings.password'), [
            'current_password' => 'password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();
        Auth::forgetGuards();

        $this->assertPasswordWasReset($user);
        $this->get(route('dashboard'))->assertOk();
    }

    private function generateOtp(User $user): string
    {
        return (new Otp)->generate($user->email, 'numeric', 6, 60)->token;
    }

    private function verifyOtp(User $user): string
    {
        $otp = $this->generateOtp($user);

        $this->post(route('password.verify.otp'), ['email' => $user->email, 'otp' => $otp])
            ->assertRedirect(route('password.reset', ['token' => $otp]));

        return $otp;
    }

    private function submitNewPassword(string $email, string $token, string $password = self::NEW_PASSWORD): TestResponse
    {
        return $this->post(route('password.store'), [
            'token' => $token,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    private function assertPasswordWasReset(User $user): void
    {
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    private function assertPasswordWasNotReset(User $user): void
    {
        $this->assertSame($user->password, $user->fresh()->password);
    }
}
