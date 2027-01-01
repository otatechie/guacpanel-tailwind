<?php

return [
    'except' => ['_test.*', 'debugbar.*', 'ignition.*', 'sanctum.*'],

    'groups' => [
        'guest' => [
            'home',
            'terms',
            'login',
            'login.store',
            'logout',
            'register',
            'register.store',
            'password.request',
            'password.email',
            'password.reset',
            'password.update',
            'password.confirm',
            'password.confirm.store',
            'two-factor.login',
            'two-factor.login.store',
            'social.*',
            'magic.*',
            'uac.*',
            'verification.*',
        ],
    ],
];
