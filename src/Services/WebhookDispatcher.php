<?php

namespace BooneStudios\Webhooks\Services;

use BooneStudios\Webhooks\Contracts\WebhookEventCatalog;
use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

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

        $endpoints = $endpointModel::query()
            ->where($tenantKey, $tenant->getKey())
            ->enabled()
            ->get()
            ->filter(fn (Model $endpoint) => method_exists($endpoint, 'subscribesTo') && $endpoint->subscribesTo($event));

        if ($endpoints->isEmpty()) {
            Log::warning('Webhook skipped: no enabled endpoints subscribed to event.', [
                'tenant_id' => $tenant->getKey(),
                'event' => $event,
            ]);

            return;
        }

        foreach ($endpoints as $endpoint) {
            $signature = hash_hmac('sha256', json_encode($payload), $endpoint->secret);

            $jobClass::dispatch(
                $endpoint->url,
                $payload,
                [$signatureHeader => $signature],
                $tenant,
                $endpoint,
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
