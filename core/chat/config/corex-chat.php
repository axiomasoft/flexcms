<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | CoreX Chat Tenant Context Bridge
    |--------------------------------------------------------------------------
    |
    | Projects the already-established CoreX tenant context into Chatom with
    | zero I/O and zero tenancy initialization.
    |
    */
    'register_chatom_providers' => true,

    'modules' => [
        'attachments' => true,
        'forum' => true,
        'poll' => true,
        'voice_message' => true,
        'webhooks' => true,
    ],

    'defaults' => [
        'channel_type' => 'support',
        'history_limit' => 50,
    ],
];
