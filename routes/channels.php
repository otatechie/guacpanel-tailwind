<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('users.{userId}', function ($user, string $userId) {
    return !$user->account_locked && !$user->disable_account && (string) $user->id === (string) $userId;
});

Broadcast::channel('system', function ($user) {
    return !$user->account_locked &&
        !$user->disable_account &&
        $user->canAny(['view-notifications', 'manage-notifications']);
});
