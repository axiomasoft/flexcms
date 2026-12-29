<?php

declare(strict_types=1);

return [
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
