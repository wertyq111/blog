<?php

return [
    'cache_ttl' => (int) env('PUBLIC_STATS_CACHE_TTL', 300),

    'chemnet_toutiao' => [
        'notify_url' => env('CHEMNET_TOUTIAO_NOTIFY_URL', 'http://api.b2b.chemnet.com/toutiao/notify.php'),
        'market_key' => env('CHEMNET_TOUTIAO_MARKET_KEY', '12345678'),
        'timeout' => (int) env('CHEMNET_TOUTIAO_TIMEOUT', 15),
    ],
];
