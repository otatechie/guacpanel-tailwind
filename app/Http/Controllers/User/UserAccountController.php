<?php

namespace App\Http\Controllers\User;

use App\Events\UserDeleted;
use App\Events\UserRestored;
use App\Models\AppNotification;
use App\Models\Setting;
use App\Models\User;
use App\Traits\FormatsUserAgent;
use App\Traits\UserAccountRestoreTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class UserAccountController extends Controller
{
    use FormatsUserAgent;
    use UserAccountRestoreTrait;

    public function index(Request $request)
    {
        $user = Auth::user();

        abort_if($user->id !== Auth::id(), 403, 'You are not authorized to access this profile.');

        $canViewSecrets = $this->canViewTwoFactorSecrets($request, $user);

        $data = [
            'user' => $this->serializeAccountUser($user),
            'qrCodeSvg' => $canViewSecrets ? $user->twoFactorQrCodeSvg() : null,
            'recoveryCodes' => $canViewSecrets ? json_decode(decrypt($user->two_factor_recovery_codes, true)) : [],
            'twoFactorSecretsLocked' =>
                filled($user->two_factor_secret) && !$canViewSecrets && !session()->has('impersonator_id'),
            'profileEnabled' => Route::has('user-profile-information.update'),
            'twoFactorEnabled' => Route::has('two-factor.enable'),
            'passwordEnabled' => Route::has('user-password.update'),
            'sessions' => $this->getUserSessionsData($user, $request->session()->getId()),
            'deactivateEnabled' => config('guacpanel.user.account.deactivate_enabled'),
            'deleteEnabled' => config('guacpanel.user.account.delete_enabled'),
            'restoreEnabled' => config('guacpanel.user.account.restore_enabled'),
            'daysToRestore' => (int) config('guacpanel.user.account.days_to_restore'),
            'deletePasswordRequired' => filled($user->password),
            'notificationsEnabled' => config('guacpanel.notifications.enabled'),
            'notificationPreferences' => $user->notificationPreferences(),
        ];

        return Inertia::render('UserAccount/IndexPage', $data);
    }

    public function updateNotificationPreferences(Request $request)
    {
        $validated = $request->validate([
            'muted_scopes' => ['array'],
            'muted_scopes.*' => ['string', Rule::in(User::MUTABLE_SCOPES)],
        ]);

        $user = $request->user();

        $user->update([
            'notification_preferences' => [
                'muted_scopes' => array_values(array_unique($validated['muted_scopes'] ?? [])),
            ],
        ]);

        return redirect()->back()->with('success', __('notifications.account.preferences_updated'));
    }

    /**
     * Everything this application holds about the signed-in user, as JSON.
     *
     * Deliberately assembled field by field rather than dumping models: a
     * $guarded model would otherwise export the password hash, the two-factor
     * secret and the recovery codes.
     */
    public function exportData(Request $request)
    {
        $user = $request->user();

        $export = [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => optional($user->email_verified_at)->toIso8601String(),
                'location' => $user->location,
                'locale' => $user->locale,
                'created_at' => optional($user->created_at)->toIso8601String(),
                'last_login_at' => optional($user->last_login_at)->toIso8601String(),
                'password_changed_at' => optional($user->password_changed_at)->toIso8601String(),
                'two_factor_enabled' => (bool) $user->two_factor_secret,
            ],
            'roles' => $user->roles->pluck('name')->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->unique()->values()->all(),
            'notification_preferences' => $user->notificationPreferences(),
            'login_history' => $user
                ->loginHistory()
                ->orderByDesc('login_at')
                ->get()
                ->map(
                    fn($entry) => [
                        'login_at' => optional($entry->login_at)->toIso8601String(),
                        'ip_address' => $entry->ip_address,
                        'user_agent' => $entry->user_agent,
                        'successful' => (bool) $entry->login_successful,
                    ],
                )
                ->all(),
            'notifications' => AppNotification::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(
                    fn($notification) => [
                        'title' => $notification->title,
                        'message' => $notification->message,
                        'type' => $notification->type,
                        'created_at' => optional($notification->created_at)->toIso8601String(),
                    ],
                )
                ->all(),
        ];

        $filename = 'account-data-' . $user->id . '-' . now()->format('Y-m-d') . '.json';

        return response()->streamDownload(
            fn() => print json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            $filename,
            ['Content-Type' => 'application/json'],
        );
    }

    public function indexTwoFactorAuthentication(Request $request)
    {
        $user = Auth::user();
        $canViewSecrets = $this->canViewTwoFactorSecrets($request, $user);

        $data = [
            'user' => $this->serializeAccountUser($user),
            'qrCodeSvg' => $canViewSecrets ? $user->twoFactorQrCodeSvg() : null,
            'recoveryCodes' => $canViewSecrets ? json_decode(decrypt($user->two_factor_recovery_codes, true)) : [],
            'twoFactorSecretsLocked' =>
                filled($user->two_factor_secret) && !$canViewSecrets && !session()->has('impersonator_id'),
            'twoFactorEnabled' => Route::has('two-factor.enable'),
        ];

        return Inertia::render('UserAccount/IndexTwoFactorAuthenticationPage', $data);
    }

    public function indexPasswordExpired()
    {
        $user = Auth::user();

        if (!$user->isPasswordExpired()) {
            return redirect()->route('home');
        }

        return Inertia::render('UserAccount/IndexPasswordExpiredPage', [
            'hasPassword' => filled($user->password),
        ]);
    }

    public function updateExpiredPassword(Request $request)
    {
        abort_if(session()->has('impersonator_id'), 403, 'Cannot change password while impersonating another user.');

        $user = Auth::user();
        $settings = Setting::first();

        abort_unless(
            $settings && $settings->password_expiry && $user->isPasswordExpired(),
            403,
            'Password has not expired.',
        );

        $key = 'user.password.expired.update:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'password' => 'Too many attempts. Please try again in ' . ceil($seconds / 60) . ' minutes.',
            ]);
        }
        RateLimiter::hit($key, 120);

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
                'password_changed_at' => $now,
                'password_expiry_at' => $now->copy()->addMonths(3),
                'remember_token' => Str::random(60),
            ])
            ->save();

        $this->purgeUserSessions($user, $request->session()->getId());
        RateLimiter::clear($key);

        session()->flash('success', 'Password has been updated successfully.');

        return redirect()->route('home');
    }

    public function session(Request $request)
    {
        $user = Auth::user();

        return Inertia::render('UserAccount/IndexSessionPage', [
            'user' => $this->serializeAccountUser($user),
            'sessions' => $this->getUserSessionsData($user, $request->session()->getId()),
        ]);
    }

    protected function getUserSessionsData(User $user, $currentSessionId = null)
    {
        $sessions = [];

        if (config('session.driver') === 'database') {
            $sessionRecords = DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getAuthIdentifier())
                ->orderBy('last_activity', 'desc')
                ->get();

            foreach ($sessionRecords as $session) {
                $sessions[] = [
                    'id' => $session->id ?? '',
                    'agent' => $this->formatAgent($session->user_agent ?? ''),
                    'ip' => $session->ip_address ?? '',
                    'lastActive' => $session->last_activity
                        ? Carbon::createFromTimestamp($session->last_activity)->diffForHumans()
                        : '',
                    'isCurrent' => ($session->id ?? '') === $currentSessionId,
                ];
            }
        }

        return $sessions;
    }

    public function deactivateAccount(Request $request)
    {
        abort_if(session()->has('impersonator_id'), 403, 'Cannot deactivate account while impersonating.');

        if (!config('guacpanel.user.account.deactivate_enabled')) {
            return redirect()->back()->with('error', 'Feature disabled in the .env file');
        }

        $user = Auth::user();

        if (!$user->canBeDeleted()) {
            return redirect()->back()->with('error', __('notifications.errors.su_status_cannot_be_modified'));
        }

        if (filled($user->password)) {
            $request->validate(['password' => ['required', 'current_password']]);
        }

        $user->update(['disable_account' => true]);
        $this->purgeUserSessions($user);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'Account has been deactivated successfully.');
    }

    public function deleteAccount(Request $request)
    {
        abort_if(session()->has('impersonator_id'), 403, 'Cannot delete account while impersonating.');

        if (!config('guacpanel.user.account.delete_enabled')) {
            return redirect()->back()->with('error', __('notifications.general.feature_disabled'));
        }

        $user = Auth::user();

        if (!$user->canBeDeleted()) {
            return redirect()->back()->with('error', __('notifications.errors.su_cannot_be_deleted'));
        }

        /* Signing other devices out already asks for the password, so ending the
           account outright cannot ask for less. Social accounts carry no password
           to check, and a live session is the only proof available for them. */
        if (filled($user->password)) {
            $request->validate(['password' => ['required', 'current_password']]);
        }

        $url = $this->setupAccountRestore($user);
        $this->purgeUserSessions($user);
        $user->delete();
        event(new UserDeleted($user, $url));

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', __('notifications.account.deleted_successfully'));
    }

    public function showRestoreAccount(Request $request)
    {
        $route = auth()->user()?->name ? 'dashboard' : 'login';

        if (!config('guacpanel.user.account.restore_enabled') || !$request->hasValidSignature()) {
            return redirect()->route($route)->with('warning', __('notifications.account.invalid_restore_link'));
        }

        if (auth()->user()) {
            return redirect()
                ->route($route)
                ->with('error', __('notifications.account.already_logged_in', ['username' => auth()->user()?->name]));
        }

        $user = User::onlyTrashed()->whereRestoreToken($request->token)->first();

        if (!$user) {
            return redirect()->route($route)->with('warning', __('notifications.account.invalid_restore_link'));
        }

        if ($user->account_locked) {
            return redirect()
                ->route($route)
                ->with(
                    'error',
                    __('notifications.account.locked', ['email' => config('guacpanel.admin.support_email')]),
                );
        }

        return Inertia::render('Auth/ConfirmRestoreAccount', [
            'restoreUrl' => $request->fullUrl(),
        ]);
    }

    public function restoreAccount(Request $request)
    {
        $route = auth()->user()?->name ? 'dashboard' : 'login';

        if (!config('guacpanel.user.account.restore_enabled')) {
            return redirect()->route($route)->with('warning', __('notifications.account.invalid_restore_link'));
        }

        if (!$request->hasValidSignature()) {
            return redirect()->route($route)->with('warning', __('notifications.account.invalid_restore_link'));
        }

        if (auth()->user()) {
            return redirect()
                ->route($route)
                ->with('error', __('notifications.account.already_logged_in', ['username' => auth()->user()?->name]));
        }

        $token = $request->token;
        $user = User::onlyTrashed()->whereRestoreToken($token)->first();

        if (!$user) {
            return redirect()->route($route)->with('warning', __('notifications.account.invalid_restore_link'));
        }

        if ($user->account_locked) {
            return redirect()
                ->route($route)
                ->with(
                    'error',
                    __('notifications.account.locked', ['email' => config('guacpanel.admin.support_email')]),
                );
        }

        $user->restore();
        $user->forceFill(['restore_token' => null])->save();
        event(new UserRestored($user));

        return redirect()->route($route)->with('success', __('notifications.account.account_restored'));
    }

    private function serializeAccountUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'location' => $user->location,
            'profile_image_type' => $user->profile_image_type,
            'two_factor_enabled' => filled($user->two_factor_secret),
            'two_factor_confirmed' => filled($user->two_factor_confirmed_at),
        ];
    }

    private function canViewTwoFactorSecrets(Request $request, User $user): bool
    {
        if (session()->has('impersonator_id') || !$user->two_factor_secret) {
            return false;
        }

        $confirmedAt = $request->session()->get('auth.password_confirmed_at');
        $recentlyConfirmed =
            is_numeric($confirmedAt) && time() - (int) $confirmedAt < config('auth.password_timeout', 10800);

        return $recentlyConfirmed ||
            $request->session()->get('status') === 'two-factor-authentication-enabled' ||
            $request->session()->get('two-factor-authentication-enabled') !== null;
    }

    private function purgeUserSessions(User $user, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $query = DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier());

        if ($exceptSessionId !== null) {
            $query->where('id', '!=', $exceptSessionId);
        }

        $query->delete();
    }
}
