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

    /**
     * Primary key of the WebhookLog row backing this logical delivery.
     *
     * Set once on the first attempt (or passed in by ReplayWebhook when
     * replaying an existing log) and reused on every subsequent retry, so a
     * single delivery is represented by exactly one WebhookLog row instead
     * of one row per attempt.
     *
     * @var string|null
     */
    public ?string $logId;

    /**
     * The number of seconds the job is allowed to run before timing out.
     *
     * @var int
     */
    public int $timeout;

    /**
     * Create a new job instance.
     *
     * @param  string  $url  The endpoint URL to deliver the webhook to.
     * @param  array  $payload  The decoded webhook payload.
     * @param  array  $headers  Extra headers to send with the request, including the signature.
     * @param  \Illuminate\Database\Eloquent\Model  $tenant  The tenant/vendor this delivery belongs to.
     * @param  \Illuminate\Database\Eloquent\Model|null  $endpoint  The endpoint model being delivered to.
     * @param  mixed  $tries  Number of attempts allowed, falls back to config.
     * @param  mixed  $backoff  Backoff schedule between attempts, falls back to config.
     * @param  string|null  $rawPayload  The exact bytes originally signed/sent, if known.
     * @param  string|null  $logId  The WebhookLog row ID to reuse, if this is a retry or replay.
     */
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

    /**
     * Handle a job failure once Laravel's built-in queue retries are exhausted.
     *
     * This runs in addition to the manual-retry-limit check in handle(),
     * covering the case where the job throws on every attempt up to $tries.
     *
     * @param  \Throwable  $exception  The exception that caused the final failure.
     * @return void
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

    /**
     * Execute the job: deliver the webhook and record the outcome.
     *
     * @return void
     */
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

        // retry_count is shared with ReplayWebhook's manual replays
        // max_retries caps attempts across both paths not just this job's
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
     * Find or create the single WebhookLog row backing this delivery.
     *
     * @param  string  $logModel  The configured WebhookLog model class.
     * @param  string  $tenantKey  The FK column name used to associate the tenant.
     * @param  array<string, mixed>  $attributes  Extra attributes to apply when creating/updating.
     * @return \Illuminate\Database\Eloquent\Model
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

    /**
     * Mark the delivery as permanently failed and notify the tenant, if configured.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $log  The WebhookLog row to mark.
     * @return void
     */
    protected function markPermanentFailure(Model $log): void
    {
        $log->update(['status' => 'permanent_failure']);

        $mailable = config('webhooks.permanent_failure_mailable');

        if (is_string($mailable) && $mailable !== '' && isset($this->tenant->email)) {
            Mail::to($this->tenant->email)->send(new $mailable($log));
        }
    }
}
