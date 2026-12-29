<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Unsafe Configuration Guard
    |--------------------------------------------------------------------------
    |
    | Allows explicitly acknowledged unsafe settings in production when true.
    |
    */
    'unsafe' => [
        'allow_in_production' => (static function (mixed $raw): bool {
            if (is_bool($raw)) {
                return $raw;
            }

            if (is_int($raw)) {
                return $raw === 1;
            }

            if (! is_string($raw)) {
                return false;
            }

            return in_array(strtolower(trim($raw)), ['true', '1'], true);
        })(env('PACKMAN_ALLOW_UNSAFE', false)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Error Problem Registry URN Prefix
    |--------------------------------------------------------------------------
    |
    | Base URN prefix used when compiling ProblemDefinition entries.
    |
    */
    'errors' => [
        'urn_prefix' => 'urn:packman:problem:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Acknowledged Dangerous Modes
    |--------------------------------------------------------------------------
    |
    | Dotted config paths explicitly acknowledged by operators.
    |
    */
    'acknowledged_dangerous_modes' => [],

    /*
    |--------------------------------------------------------------------------
    | Runtime Config Gate Build Commands
    |--------------------------------------------------------------------------
    |
    | Additional Artisan command names that run during container image build
    | or deployment packaging and should skip runtime-only checks.
    |
    */
    'runtime_gate' => [
        'build_commands' => [],
    ],
];
