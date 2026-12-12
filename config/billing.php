<?php

declare(strict_types=1);

use Andriichuk\LaravelBilling\Models\Customer;
use Andriichuk\LaravelBilling\Models\Subscription;
use Andriichuk\LaravelBilling\Models\Transaction;
use Andriichuk\LaravelBilling\Models\WebhookEvent;

return [
    'default' => env('BILLING_DRIVER'),
    'drivers' => [
        'fake' => ['enabled' => false, 'secret' => null],
    ],
    'models' => [
        'customer' => Customer::class,
        'subscription' => Subscription::class,
        'transaction' => Transaction::class,
        'webhook_event' => WebhookEvent::class,
    ],
    'webhooks' => [
        'enabled' => env('BILLING_WEBHOOKS_ENABLED', false),
        'drivers' => array_values(array_filter(array_map('trim', explode(',', (string) env('BILLING_WEBHOOK_DRIVERS', ''))))),
        'path' => 'billing/webhooks/{driver}',
        'middleware' => [],
        'connection' => null,
        'queue' => null,
        'retention_days' => 90,
        'stuck_after_minutes' => 15,
    ],
    'reconciliation' => ['chunk_size' => 100],
];
