<?php

namespace BooneStudios\Webhooks\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendWebhookNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout;

    public function __construct(
        public string $url,
        public array $payload,
        public array $headers,
        public Model $tenant,
        public ?Model $endpoint = null,
        public $tries = null,
        public $backoff = null,
    ) {
        $this->tries ??= (int) config('webhooks.tries', 5);
        $this->backoff ??= config('webhooks.backoff', [60, 120, 300]);

        $deliveryTimeout = (int) config('webhooks.delivery_timeout', 10);

        $this->onQueue((string) config('webhooks.queue', 'webhooks'));
        $this->timeout = $deliveryTimeout + 5;
    }

    public function handle(): void
    {
        $secret = $this->endpoint?->secret;

        if ($secret === null) {
            Log::warning('Webhook skipped — missing endpoint secret.', [
                'tenant_id' => $this->tenant->getKey(),
                'endpoint_id' => $this->endpoint?->getKey(),
            ]);

            return;
        }

        $logModel = (string) config('webhooks.log_model');
        $tenantKey = (string) config('webhooks.tenant_foreign_key', 'tenant_id');

        $log = $logModel::create([
            $tenantKey => $this->tenant->getKey(),
            'webhook_endpoint_id' => $this->endpoint?->getKey(),
            'event' => $this->payload['event'] ?? 'unknown',
            'payload' => $this->payload,
            'url' => $this->url,
            'retry_count' => $this->attempts() - 1,
            'retried_at' => $this->attempts() > 1 ? now() : null,
        ]);

        try {
            $response = Http::timeout((int) config('webhooks.delivery_timeout', 10))
                ->withHeaders($this->headers)
                ->post($this->url, $this->payload);
        } catch (ConnectionException $exception) {
            $log->update([
                'status' => 'failed',
                'http_code' => null,
                'response' => $exception->getMessage(),
                'delivered_at' => now(),
            ]);

            throw $exception;
        }

        $log->update([
            'status' => $response->successful() ? 'success' : 'failed',
            'http_code' => $response->status(),
            'response' => $response->body(),
            'delivered_at' => now(),
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Webhook delivery failed.');
        }
    }
}
