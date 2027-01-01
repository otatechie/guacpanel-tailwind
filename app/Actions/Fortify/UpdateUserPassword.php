<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * @param array<string, string> $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make(
            $input,
            [
                'current_password' => ['required', 'string', 'current_password:web'],
                'password' => $this->passwordRules(),
            ],
            [
                'current_password.current_password' => __(
                    'The provided password does not match your current password.',
                ),
            ],
        )->validateWithBag('updatePassword');

        $now = now();
        $user
            ->forceFill([
                'password' => Hash::make($input['password']),
                'password_changed_at' => $now,
                'password_expiry_at' => $now->copy()->addMonths(3),
                'force_password_change' => false,
                'remember_token' => Str::random(60),
            ])
            ->save();

        if (config('session.driver') === 'database') {
            $currentSessionId = request()?->hasSession() ? request()->session()->getId() : null;
            $query = DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getAuthIdentifier());

            if ($currentSessionId) {
                $query->where('id', '!=', $currentSessionId);
            }

            $query->delete();
        }

        session()->flash('success', 'Your password has been changed successfully.');
    }
}
