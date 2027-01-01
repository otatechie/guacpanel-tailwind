<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ImpersonationController extends Controller
{
    public function start(Request $request, User $user)
    {
        $impersonator = $request->user();

        if (!$impersonator->hasPermissionTo('impersonate-users')) {
            abort(403, 'You do not have permission to impersonate users.');
        }

        if (session()->has('impersonator_id')) {
            return back()->with('error', 'You are already impersonating another user.');
        }

        if ($impersonator->id === $user->id) {
            return back()->with('error', 'You cannot impersonate yourself.');
        }

        if ($user->isSuperUser() && !$impersonator->isSuperUser()) {
            return back()->with('error', 'You cannot impersonate a super admin.');
        }

        if (!$impersonator->isSuperUser()) {
            $impersonatorPerms = $impersonator->getAllPermissions()->pluck('name');
            $targetPerms = $user->getAllPermissions()->pluck('name');

            if ($targetPerms->diff($impersonatorPerms)->isNotEmpty()) {
                return back()->with('error', 'You cannot impersonate a user with higher privileges.');
            }
        }

        if ($user->account_locked || $user->disable_account) {
            return back()->with('error', 'You cannot impersonate a locked or disabled account.');
        }

        session()->put('impersonator_id', $impersonator->id);
        session()->put('impersonator_name', $impersonator->name);

        Log::info('User impersonation started', [
            'impersonator_id' => $impersonator->id,
            'impersonator_name' => $impersonator->name,
            'impersonated_id' => $user->id,
            'impersonated_name' => $user->name,
            'ip' => $request->ip(),
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()
            ->route('dashboard')
            ->with('success', "Now viewing as {$user->name}");
    }

    public function stop(Request $request)
    {
        $impersonatorId = session()->get('impersonator_id');

        if (!$impersonatorId) {
            return redirect()->route('dashboard')->with('error', 'You are not impersonating anyone.');
        }

        $impersonator = User::find($impersonatorId);

        if (!$impersonator || $impersonator->account_locked || $impersonator->disable_account) {
            session()->forget(['impersonator_id', 'impersonator_name']);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Original user is no longer available.');
        }

        $impersonatedName = $request->user()->name;

        Log::info('User impersonation ended', [
            'impersonator_id' => $impersonator->id,
            'impersonator_name' => $impersonator->name,
            'impersonated_name' => $impersonatedName,
        ]);

        session()->forget(['impersonator_id', 'impersonator_name']);

        Auth::login($impersonator);
        $request->session()->regenerate();

        return redirect()
            ->route('admin.user.index')
            ->with('success', "Stopped viewing as {$impersonatedName}");
    }
}
