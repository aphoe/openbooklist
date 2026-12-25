<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\NewPasswordRequest;
use App\Models\User;
use App\Notifications\Auth\PasswordChangedNotification;
use App\Repositories\UserRepository;

class NewPasswordController extends Controller
{
    private const VERIFICATION_LIFETIME_MINUTES = 15;

    /**
     * Handle an incoming new password request.
     */
    public function __invoke(NewPasswordRequest $request, UserRepository $repository)
    {
        $verification = $request->session()->get('password_reset_verified');

        if (! $this->isVerified($request, $verification)) {
            return back()->withErrors(['token' => 'Your verification code is invalid or has expired. Please request a new one.']);
        }

        $user = User::where('email', $verification['email'])->first();

        if (! $user) {
            return back()->withErrors(['email' => 'We can\'t find a user with that email address.']);
        }

        $repository->updatePassword($user, $request->safe()->string('password'));

        $user->notify(new PasswordChangedNotification);

        $request->session()->forget(['password_reset_email', 'password_reset_verified']);

        return redirect()->route('login')->with('status', 'Your password has been reset successfully!');
    }

    /**
     * Determine if this session verified an OTP for the submitted email and token recently enough.
     *
     * @param  array{email: string, token: string, verified_at: int}|null  $verification
     */
    private function isVerified(NewPasswordRequest $request, ?array $verification): bool
    {
        if ($verification === null) {
            return false;
        }

        $oldestAllowed = now()->subMinutes(self::VERIFICATION_LIFETIME_MINUTES)->getTimestamp();

        return $verification['verified_at'] >= $oldestAllowed
            && hash_equals($verification['email'], (string) $request->safe()->string('email'))
            && hash_equals($verification['token'], (string) $request->safe()->string('token'));
    }
}
