<?php

declare(strict_types=1);

return [
    'testMode' => true,
    'sandbox_mode' => true,
    'salesOpen' => true,
    'store' => 'shop1',
    'seller' => 'seller1',
    'channel' => 'retail',
    'currency' => 'RUB',
    'locale' => 'ru',
    'default_locale' => 'ru',
    'pickup' => ['provider' => 'local', 'code' => 'p1'],
    'sku' => '',
    'slug' => 'shop/catalog',
    'refs' => [],
    'receiver' => [
        'enabled' => false,
        'paused' => false,
        'testMode' => true,
        'receiverId' => 'receiver-1',
        'source' => 'i1/s1/retail',
        'scopeRef' => 's1',
        'baseUrl' => '',
        'keyId' => 'store-s1-v1',
        'sendSecret' => '',
        'replySecret' => '',
        'timeoutSeconds' => 5,
        'clockSkewSeconds' => 300,
    ],
];
