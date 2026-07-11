<?php

namespace BooneStudios\Webhooks\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendWebhookNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout;

    /**
     * Primary key of the WebhookLog row backing this logical delivery.
     * Set once on the first attempt (or passed in by ReplayWebhook when
     * replaying an existing log) and reused on every subsequent retry, so a
     * single delivery is represented by exactly one WebhookLog row instead
     * of one row per attempt.
     */
    public ?string $logId;

    public function __construct(
        public string $url,
        public array $payload,
        public array $headers,
        public Model $tenant,
        public ?Model $endpoint = null,
        public $tries = null,
        public $backoff = null,
        public ?string $rawPayload = null,
        ?string $logId = null,
    ) {
        $this->logId = $logId;
        $this->tries ??= (int) config('webhooks.tries', 5);
        $this->backoff ??= config('webhooks.backoff', [60, 120, 300]);
        $this->rawPayload ??= json_encode($this->payload);

        $deliveryTimeout = (int) config('webhooks.delivery_timeout', 10);

        $this->onQueue((string) config('webhooks.queue', 'webhooks'));
        $this->timeout = $deliveryTimeout + 5;
    }

    public function handle(): void
    {
        $logModel = (string) config('webhooks.log_model');
        $tenantKey = (string) config('webhooks.tenant_foreign_key', 'tenant_id');
        $maxRetries = (int) config('webhooks.max_retries', 3);

        $secret = $this->endpoint?->secret;

        if ($secret === null) {
            Log::warning('Webhook skipped — missing endpoint secret.', [
                'tenant_id' => $this->tenant->getKey(),
                'endpoint_id' => $this->endpoint?->getKey(),
            ]);

            // Still record this in the delivery log so it's visible in the
            // UI instead of only existing as a log-file warning.
            $this->log($logModel, $tenantKey, [
                'status' => 'misconfigured',
                'response' => 'Webhook endpoint has no secret configured; delivery was not attempted.',
                'delivered_at' => now(),
            ]);

            return;
        }

        // retry_count is a single counter shared between this job's own
        // automatic retries and ReplayWebhook's manual replays (see
        // ReplayWebhook::replay()), so config('webhooks.max_retries') caps
        // the total number of attempts across both paths. Each attempt
        // (automatic or manual) increments the same counter before it is
        // allowed to proceed.
        $log = $this->log($logModel, $tenantKey);

        if ($log->retry_count >= $maxRetries) {
            $this->markPermanentFailure($log);

            return;
        }

        $log->increment('retry_count');
        $log->update(['retried_at' => now()]);
        $log->refresh();

        try {
            $response = Http::timeout((int) config('webhooks.delivery_timeout', 10))
                ->withHeaders($this->headers)
                ->withBody($this->rawPayload, 'application/json')
                ->post($this->url);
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

    /**
     * Once Laravel's built-in queue retries ($tries/backoff) are exhausted,
     * mark the delivery permanently failed and notify. This runs in
     * addition to the manual-retry-limit check in handle(), covering the
     * case where the job throws on every attempt up to $tries.
     */
    public function failed(Throwable $exception): void
    {
        if ($this->logId === null) {
            return;
        }

        $logModel = (string) config('webhooks.log_model');
        $log = $logModel::find($this->logId);

        if ($log === null || $log->status === 'permanent_failure') {
            return;
        }

        $this->markPermanentFailure($log);
    }

    protected function markPermanentFailure(Model $log): void
    {
        $log->update(['status' => 'permanent_failure']);

        $mailable = config('webhooks.permanent_failure_mailable');

        if (is_string($mailable) && $mailable !== '' && isset($this->tenant->email)) {
            Mail::to($this->tenant->email)->send(new $mailable($log));
        }
    }

    /**
     * Find or create the single WebhookLog row backing this delivery.
     *
     * @param  array<string, mixed>  $attributes  Extra attributes to apply when creating/updating.
     */
    protected function log(string $logModel, string $tenantKey, array $attributes = []): Model
    {
        if ($this->logId !== null) {
            $log = $logModel::find($this->logId);

            if ($log !== null) {
                if ($attributes !== []) {
                    $log->update($attributes);
                }

                return $log;
            }
        }

        $log = $logModel::create(array_merge([
            $tenantKey => $this->tenant->getKey(),
            'webhook_endpoint_id' => $this->endpoint?->getKey(),
            'event' => $this->payload['event'] ?? 'unknown',
            'payload' => $this->payload,
            'payload_raw' => $this->rawPayload,
            'url' => $this->url,
            'retry_count' => 0,
        ], $attributes));

        $this->logId = (string) $log->getKey();

        return $log;
    }
}
