<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Auth\EmailVerificationRequest as BaseEmailVerificationRequest;

class EmailVerificationRequest extends BaseEmailVerificationRequest
{
    protected function prepareForValidation(): void
    {
        if (config('guacpanel.auth_required_to_verify_email')) {
            return;
        }

        $user = User::findOrFail($this->route('id'));

        $this->setUserResolver(function () use ($user) {
            return $user;
        });
    }
}
