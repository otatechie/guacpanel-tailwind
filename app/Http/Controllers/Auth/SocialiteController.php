<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\Facades\Socialite;
use Spatie\Permission\Models\Role;

class SocialiteController extends Controller
{
    private const ALLOWED_PROVIDERS = ['google', 'facebook', 'github', 'linkedin'];

    private $redirectSuccessLogin = 'dashboard';

    private function ensureProviderEnabled(string $provider): void
    {
        abort_unless(
            in_array($provider, self::ALLOWED_PROVIDERS, true) && Config::get("services.{$provider}.enabled") === true,
            404,
        );
    }

    public function getSocialRedirect(Request $request, string $provider)
    {
        $this->ensureProviderEnabled($provider);

        return Socialite::driver($provider)->redirect();
    }

    public function handleSocialCallback(Request $request, string $provider)
    {
        $this->ensureProviderEnabled($provider);

        if (
            $request->filled('denied') || // denied param is present and not empty
            $request->has('error') || // any error param present
            !$request->has('code') // code is missing
        ) {
            return redirect()
                ->route('login')
                ->with('error', __('notifications.login.sm_unable_to_login_with') . Str::ucfirst($provider) . '.');
        }

        $socialUser = Socialite::driver($provider)->user();
        $email = $socialUser->getEmail();

        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()
                ->route('login')
                ->with('error', __('notifications.login.sm_unable_to_login_with') . Str::ucfirst($provider) . '.');
        }

        $raw = is_array($socialUser->user ?? null) ? $socialUser->user : [];
        if (
            (array_key_exists('email_verified', $raw) && !$raw['email_verified']) ||
            (array_key_exists('verified_email', $raw) && !$raw['verified_email'])
        ) {
            return redirect()
                ->route('login')
                ->with('error', __('notifications.login.sm_unable_to_login_with') . Str::ucfirst($provider) . '.');
        }

        $existingUser = User::where('email', Str::lower($email))->first();

        if ($existingUser) {
            if ($existingUser->account_locked) {
                return redirect()
                    ->route('login')
                    ->with(
                        'error',
                        __('notifications.account.locked', ['email' => config('guacpanel.admin.support_email')]),
                    );
            }

            if ($existingUser->disable_account) {
                return redirect()
                    ->route('login')
                    ->with(
                        'warning',
                        __('notifications.account.disabled', ['email' => config('guacpanel.admin.support_email')]),
                    );
            }

            if ($this->requiresTwoFactorChallenge($existingUser)) {
                $request->session()->put([
                    'login.id' => $existingUser->getKey(),
                    'login.remember' => false,
                ]);

                return redirect()->route('two-factor.login');
            }

            Auth::login($existingUser);
            $request->session()->regenerate();

            return redirect()
                ->intended($this->redirectSuccessLogin)
                ->with('success', Str::ucfirst($provider) . __('notifications.login.sm_login_successful'));
        }

        if (!config('guacpanel.registration_enabled') || !Features::enabled(Features::registration())) {
            return redirect()
                ->route('login')
                ->with('error', __('notifications.login.sm_unable_to_login_with') . Str::ucfirst($provider) . '.');
        }

        $newUser = User::create([
            'name' => $socialUser->getName() ?: Str::before($email, '@'),
            'email' => Str::lower($email),
            'password' => null,
        ]);

        $newUser->markEmailAsVerified();

        $regularRole = config('seeders.users.regular.role');
        if ($regularRole && Role::where('name', $regularRole)->exists()) {
            $newUser->assignRole($regularRole);
        }

        event(new Registered($newUser));
        event(new Verified($newUser));

        Auth::login($newUser);
        $request->session()->regenerate();

        return redirect()
            ->intended('/dashboard')
            ->with('success', Str::ucfirst($provider) . __('notifications.register.sm_registration_successful'));
    }

    private function requiresTwoFactorChallenge(User $user): bool
    {
        if (!Features::enabled(Features::twoFactorAuthentication())) {
            return false;
        }

        if (Fortify::confirmsTwoFactorAuthentication()) {
            return !is_null($user->two_factor_secret) && !is_null($user->two_factor_confirmed_at);
        }

        return !is_null($user->two_factor_secret);
    }
}
