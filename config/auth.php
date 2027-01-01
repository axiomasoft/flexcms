<?php

declare(strict_types=1);

use Flex\Identity\Models\Customer;
use Flex\Identity\Models\StaffUser;
use Illuminate\Foundation\Auth\User;

return [
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'staff' => [
            'driver' => 'session',
            'provider' => 'staff_users',
        ],
        'customer' => [
            'driver' => 'session',
            'provider' => 'customers',
        ],
        'mcp' => [
            'driver' => 'agent_bearer',
        ],
    ],
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],
        'staff_users' => [
            'driver' => 'eloquent',
            'model' => StaffUser::class,
        ],
        'customers' => [
            'driver' => 'eloquent',
            'model' => Customer::class,
        ],
    ],
    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],
    'password_timeout' => (int) env('AUTH_PASSWORD_TIMEOUT', 10800),
];
