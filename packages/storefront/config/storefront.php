<?php

declare(strict_types=1);

// The installation and first site (i1/s1) are pinned by the signed Store step.
return [
    'testMode' => true,
    'salesOpen' => true,
    'store' => 'shop1',
    'seller' => 'seller1',
    'channel' => 'retail',
    'currency' => 'RUB',
    'locale' => 'ru',
    'pickup' => ['provider' => 'local', 'code' => 'p1'],
    'sku' => 'MUG-01',
    'slug' => 'shop/cup',
    'receiver' => [
        'enabled' => false,
        'paused' => false,
        'testMode' => true,
        'receiverId' => 'test-receiver-1',
        'source' => 'i1/s1/retail',
        'scopeRef' => 's1',
        'baseUrl' => '',
        'keyId' => 'test-store-s1-v1',
        'sendSecret' => '',
        'replySecret' => '',
        'timeoutSeconds' => 5,
        'clockSkewSeconds' => 300,
    ],
];
