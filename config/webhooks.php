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

    /*
     * max_retries and tries both bound retries, but at different layers —
     * they are NOT independent knobs, so read this before changing either:
     *
     * - retry_count on the WebhookLog row is a single counter incremented by
     *   EVERY delivery attempt, whether it comes from Laravel's automatic
     *   queue retries (SendWebhookNotification::handle(), driven by $tries/
     *   $backoff below) or a manual ReplayWebhook::replay() call. max_retries
     *   caps that combined total: once retry_count >= max_retries, both the
     *   job and replay() refuse to attempt delivery again and the log is
     *   marked permanent_failure.
     * - tries/backoff only control how many times the QUEUE WORKER will
     *   automatically re-invoke a single dispatched job before giving up and
     *   calling failed() (which also marks the log permanent_failure). They
     *   do not know about, and are not incremented by, manual replays.
     *
     * In practice: set tries/backoff to whatever automatic-retry cadence you
     * want for a single dispatch, and set max_retries to the total lifetime
     * attempt budget (automatic + manual) you want to allow for a delivery.
     * max_retries should typically be >= tries, otherwise automatic retries
     * alone will exhaust the budget before a human ever gets to replay.
     */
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
    | Tenant Model
    |--------------------------------------------------------------------------
    |
    | Fully-qualified class name of the host application's tenant/owner model.
    | WebhookLog::tenant() uses this to resolve the owning tenant via the
    | tenant_foreign_key column above. Must be set for replay() to work.
    |
    */

    'tenant_model' => null,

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
