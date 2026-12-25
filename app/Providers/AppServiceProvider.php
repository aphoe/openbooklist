<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        LogViewer::auth(function ($request) {
            return $request->user() instanceof User && $request->user()->id === User::first()?->id;
        });

        $this->configureRateLimiting();
    }

    /**
     * Configure the rate limiters protecting the OTP and password reset routes.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('password-otp-verify', fn (Request $request): array => $this->otpLimits(
            $request, $request->session()->get('password_reset_email', $request->input('email')), 20, 'otp'
        ));

        RateLimiter::for('registration-otp-verify', fn (Request $request): array => $this->otpLimits(
            $request, $request->session()->get('registration_email'), 20, 'otp'
        ));

        RateLimiter::for('password-otp-send', fn (Request $request): array => $this->otpLimits(
            $request, $request->input('email'), 10, 'email'
        ));

        RateLimiter::for('registration-otp-send', fn (Request $request): array => $this->otpLimits(
            $request, $request->session()->get('registration_email'), 10, 'email'
        ));

        RateLimiter::for('password-reset', fn (Request $request): array => $this->otpLimits(
            $request, $request->input('email'), 20, 'token'
        ));
    }

    /**
     * Limit attempts per email and IP address, and per email across all IP addresses.
     *
     * @return array<int, Limit>
     */
    private function otpLimits(Request $request, mixed $email, int $hourlyLimit, string $errorField): array
    {
        $email = is_scalar($email) || $email instanceof \Stringable
            ? Str::transliterate(Str::lower((string) $email))
            : '';

        $response = fn (): RedirectResponse => back()->withErrors([
            $errorField => 'Too many attempts. Please try again later.',
        ]);

        $limits = [Limit::perMinute(5)->by("minute|{$email}|{$request->ip()}")->response($response)];

        if ($email !== '') {
            $limits[] = Limit::perHour($hourlyLimit)->by("hour|{$email}")->response($response);
        }

        return $limits;
    }
}
