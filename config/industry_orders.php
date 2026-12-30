<?php

use App\Ai\Orders\FmcgDistributorSkill;

return [
    'enabled' => env('AI_INDUSTRY_ORDERS_ENABLED', false),
    'transport' => env('AI_ORDER_TRANSPORT', 'meta'),
    'auto_send_on_approve' => (bool) env('AI_ORDER_AUTO_SEND_ON_APPROVE', false),
    'allow_unknown_customers' => (bool) env('AI_ORDER_ALLOW_UNKNOWN_CUSTOMERS', false),
    'replica_disk' => env('AI_ORDER_REPLICA_DISK', 'ai_private'),
    'daily_reads' => (int) env('AI_ORDER_DAILY_READS', 100),
    'skills' => [
        'fmcg' => [
            'distribution' => FmcgDistributorSkill::class,
            'route_distribution' => FmcgDistributorSkill::class,
        ],
    ],
    // One Meta app. Each business number belongs to exactly one branch and dispatch warehouse.
    'channels' => json_decode((string) env('AI_ORDER_CHANNELS', '{}'), true) ?: [],
    'app_secret' => env('AI_ORDER_APP_SECRET'),
    'verify_token' => env('AI_ORDER_VERIFY_TOKEN'),
    'access_token' => env('AI_ORDER_ACCESS_TOKEN'),
    'version' => env('AI_ORDER_GRAPH_VERSION', 'v22.0'),
];
