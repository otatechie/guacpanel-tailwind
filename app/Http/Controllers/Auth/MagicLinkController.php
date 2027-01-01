<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\MagicLoginLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Spatie\Permission\Models\Role;

class MagicLinkController extends Controller
{
    protected function checkPasswordlessEnabled()
    {
        $passwordlessEnabled = Cache::rememberForever('passwordless_login', function () {
            return DB::table('settings')->value('passwordless_login') ?? true;
        });

        if (!$passwordlessEnabled) {
            abort(404, 'Passwordless login is disabled.');
        }
    }

    protected function checkRegistrationEnabled(): void
    {
        if (!config('guacpanel.registration_enabled') || !Features::enabled(Features::registration())) {
            abort(404, 'Registration is disabled.');
        }
    }

    public function create()
    {
        $this->checkPasswordlessEnabled();
        $this->checkRegistrationEnabled();

        return Inertia::render('Auth/RegisterMagicLink');
    }

    public function store(Request $request)
    {
        $this->checkPasswordlessEnabled();
        $this->checkRegistrationEnabled();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
        ]);

        $key = 'magic_link_registration_' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'email' => "Too many registration attempts. Please try again in {$seconds} seconds.",
            ]);
        }
        RateLimiter::hit($key, 300); // 5 minutes

        $user = User::create([
            'name' => $validated['name'],
            'email' => Str::lower($validated['email']),
        ]);

        $regularRole = config('seeders.users.regular.role');
        if ($regularRole && Role::where('name', $regularRole)->exists()) {
            $user->assignRole($regularRole);
        }

        $this->sendLoginLink($user, true);
        session()->flash('success', 'Account created! Check your email for the login link.');

        return back();
    }

    public function login(Request $request)
    {
        $this->checkPasswordlessEnabled();

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $normalizedEmail = Str::lower($validated['email']);
        $ipKey = 'magic_link_login_' . $request->ip();
        $emailKey = 'magic_link_login_email_' . sha1($normalizedEmail);

        if (RateLimiter::tooManyAttempts($ipKey, 5) || RateLimiter::tooManyAttempts($emailKey, 3)) {
            $seconds = max(RateLimiter::availableIn($ipKey), RateLimiter::availableIn($emailKey));

            return back()->withErrors([
                'email' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ]);
        }
        RateLimiter::hit($ipKey, 60); // 1 minute
        RateLimiter::hit($emailKey, 60);

        $user = User::where('email', $normalizedEmail)->first();

        if ($user && !$user->account_locked && !$user->disable_account) {
            $this->sendLoginLink($user, false);
        }

        session()->flash('success', 'If an account exists for that email address, we have emailed a magic login link.');

        return back();
    }

    protected function sendLoginLink(User $user, bool $isNewUser = false)
    {
        $this->checkPasswordlessEnabled();

        $token = Str::random(64);
        $expiryMinutes = 10;

        Cache::put(
            "magic_link:{$token}",
            [
                'user_id' => $user->id,
                'created_at' => now()->timestamp,
            ],
            now()->addMinutes($expiryMinutes),
        );

        $url = URL::temporarySignedRoute('magic.login.authenticate', now()->addMinutes($expiryMinutes), [
            'token' => $token,
        ]);

        Mail::to($user)->send(new MagicLoginLink($url, $isNewUser));
    }

    public function authenticate(Request $request)
    {
        $this->checkPasswordlessEnabled();

        if (!$request->hasValidSignature()) {
            return redirect()->route('login')->with('error', 'This magic link has expired. Please request a new one.');
        }

        $cacheKey = "magic_link:{$request->token}";
        $tokenData = Cache::get($cacheKey);

        if (!$tokenData || !is_array($tokenData) || !isset($tokenData['user_id'])) {
            return redirect()
                ->route('login')
                ->with('error', 'This magic link has expired or is invalid. Please request a new one.');
        }

        $createdAt = $tokenData['created_at'] ?? 0;
        if (now()->timestamp - $createdAt > 600) {
            Cache::forget($cacheKey);

            return redirect()->route('login')->with('error', 'This magic link has expired. Please request a new one.');
        }

        Cache::forget($cacheKey);

        $user = User::findOrFail($tokenData['user_id']);

        if ($user->account_locked) {
            return redirect()
                ->route('login')
                ->with(
                    'error',
                    __('notifications.account.locked', ['email' => config('guacpanel.admin.support_email')]),
                );
        }

        if ($user->disable_account) {
            return redirect()
                ->route('login')
                ->with(
                    'warning',
                    __('notifications.account.disabled', ['email' => config('guacpanel.admin.support_email')]),
                );
        }

        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        if ($this->requiresTwoFactorChallenge($user)) {
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => false,
            ]);

            return redirect()->route('two-factor.login');
        }

        auth()->guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()
            ->intended(config('fortify.home'))
            ->with('success', 'Welcome back! You have been successfully logged in.');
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
