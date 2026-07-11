<?php

namespace BooneStudios\Webhooks\Services;

use BooneStudios\Webhooks\Contracts\WebhookEventCatalog;
use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class WebhookDispatcher
{
    public function dispatch(Model $tenant, string $event, array $payload): void
    {
        if (! $this->eventIsImplemented($event)) {
            return;
        }

        $endpointModel = (string) config('webhooks.endpoint_model');
        $tenantKey = (string) config('webhooks.tenant_foreign_key', 'tenant_id');
        $signatureHeader = (string) config('webhooks.signature_header', 'X-Webhook-Signature');
        $jobClass = (string) config('webhooks.job', SendWebhookNotification::class);

        $query = $endpointModel::query()
            ->where($tenantKey, $tenant->getKey())
            ->enabled();

        // Push the event-subscription filter into SQL when the underlying
        // column is a JSON array (the shipped `events` column), so we don't
        // load every enabled endpoint into memory just to filter in PHP.
        if (Schema::hasColumn((new $endpointModel)->getTable(), 'events')) {
            $query->whereJsonContains('events', $event);
        }

        $endpoints = $query->get()
            ->filter(fn (Model $endpoint) => method_exists($endpoint, 'subscribesTo') && $endpoint->subscribesTo($event));

        if ($endpoints->isEmpty()) {
            Log::warning('Webhook skipped: no enabled endpoints subscribed to event.', [
                'tenant_id' => $tenant->getKey(),
                'event' => $event,
            ]);

            return;
        }

        // Serialize the payload exactly once — this same JSON string is used
        // both to compute the HMAC signature and, in the job, as the literal
        // request body, so the signed bytes and transmitted bytes can never
        // drift apart.
        $rawPayload = json_encode($payload);

        foreach ($endpoints as $endpoint) {
            $signature = hash_hmac('sha256', $rawPayload, $endpoint->secret);

            $jobClass::dispatch(
                $endpoint->url,
                $payload,
                [$signatureHeader => $signature],
                $tenant,
                $endpoint,
                rawPayload: $rawPayload,
            );
        }
    }

    protected function eventIsImplemented(string $event): bool
    {
        $catalog = config('webhooks.event_catalog');

        if (! is_string($catalog) || $catalog === '') {
            return true;
        }

        $instance = app($catalog);

        if (! $instance instanceof WebhookEventCatalog) {
            return true;
        }

        return $instance->isImplemented($event);
    }
}
