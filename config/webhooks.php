<?php

use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use BooneStudios\Webhooks\Mail\WebhookPermanentFailure;
use BooneStudios\Webhooks\Models\WebhookEndpoint;
use BooneStudios\Webhooks\Models\WebhookLog;

return [

    /*
    |--------------------------------------------------------------------------
    | Signature Header
    |--------------------------------------------------------------------------
    */

    'signature_header' => env('WEBHOOKS_SIGNATURE_HEADER', 'X-Webhook-Signature'),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    */

    'queue' => env('WEBHOOKS_QUEUE', 'webhooks'),

    'delivery_timeout' => (int) env('WEBHOOKS_DELIVERY_TIMEOUT', 10),

    'max_retries' => (int) env('WEBHOOKS_MAX_RETRIES', 3),

    'tries' => 5,

    'backoff' => [60, 120, 300],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | endpoint_model must support: query by tenant FK, enabled scope,
    | subscribesTo($event), url, secret, and tenant foreign key.
    |
    | log_model stores delivery attempts.
    |
    */

    'endpoint_model' => WebhookEndpoint::class,

    'log_model' => WebhookLog::class,

    'job' => SendWebhookNotification::class,

    'tenant_foreign_key' => 'tenant_id',

    /*
    |--------------------------------------------------------------------------
    | Event Catalog
    |--------------------------------------------------------------------------
    |
    | Class implementing BooneStudios\Webhooks\Contracts\WebhookEventCatalog.
    | When null, all events are considered implemented.
    |
    */

    'event_catalog' => null,

    /*
    |--------------------------------------------------------------------------
    | Permanent Failure Notification
    |--------------------------------------------------------------------------
    |
    | Mailable class receiving the delivery log. Set to null to disable.
    | The tenant model must expose an `email` attribute.
    |
    */

    'permanent_failure_mailable' => WebhookPermanentFailure::class,

];
