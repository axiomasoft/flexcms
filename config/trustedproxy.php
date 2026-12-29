<?php

declare(strict_types=1);

use Illuminate\Http\Request;

return [
    /*
     * Comma-separated list of trusted proxy IPs/CIDRs, or '*' for all.
     * Configured strictly here (never via env() inside middleware).
     */
    'proxies' => env('TRUSTED_PROXIES'),

    /*
     * Forwarded headers honored from trusted proxies.
     */
    'headers' => Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO,
];
