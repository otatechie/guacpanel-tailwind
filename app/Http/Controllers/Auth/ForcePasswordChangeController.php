<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller as ParentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class ForcePasswordChangeController extends ParentController
{
    public function edit(Request $request)
    {
        $user = $request->user();

        if ($user->force_password_change) {
            return Inertia::render('Auth/ChangePassword', [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'has_password' => filled($user->password),
                ],
            ]);
        }

        return redirect()->route('home');
    }

    public function update(Request $request)
    {
        abort_if(session()->has('impersonator_id'), 403, 'Cannot change password while impersonating another user.');

        $user = $request->user();
        abort_unless($user->force_password_change, 403, 'Password change is not required.');

        $key = 'user.password.change.update:' . $user->id;
        $maxAttempts = 3;
        $decaySeconds = 120;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts, $decaySeconds)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'password' => 'Too many attempts. Please try again in ' . ceil($seconds / 60) . ' minutes.',
            ]);
        }

        RateLimiter::hit($key, $decaySeconds);

        $rules = [
            'password' => ['required', 'confirmed', Password::default()->letters()->mixedCase()->numbers()->symbols()],
        ];

        if (filled($user->password)) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $validatedData = $request->validate($rules);

        if (filled($user->password) && Hash::check($validatedData['password'], $user->password)) {
            return back()->withErrors([
                'password' => 'Your new password cannot be the same as your current password.',
            ]);
        }

        $now = now();
        $user
            ->forceFill([
                'password' => Hash::make($validatedData['password']),
                'force_password_change' => false,
                'password_changed_at' => $now,
                'password_expiry_at' => $now->copy()->addMonths(3),
                'remember_token' => Str::random(60),
            ])
            ->save();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getAuthIdentifier())
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        RateLimiter::clear($key);
        session()->flash('success', 'Password has been updated successfully.');

        return redirect()->route('home');
    }
}
