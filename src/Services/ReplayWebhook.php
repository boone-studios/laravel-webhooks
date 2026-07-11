<?php

namespace BooneStudios\Webhooks\Services;

use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class ReplayWebhook
{
    /**
     * Re-dispatch delivery of a previously logged webhook.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $log  The WebhookLog row to replay.
     * @return void
     */
    public function replay(Model $log): void
    {
        $maxRetries = (int) config('webhooks.max_retries', 3);
        $signatureHeader = (string) config('webhooks.signature_header', 'X-Webhook-Signature');
        $tenantKey = (string) config('webhooks.tenant_foreign_key', 'tenant_id');

        $log->loadMissing(['webhookEndpoint']);

        $endpoint = $log->webhookEndpoint;
        $secret = $endpoint?->secret;
        $tenant = $this->resolveTenant($log, $tenantKey);

        if (! $tenant || ! $secret) {
            throw new RuntimeException('Endpoint or webhook secret missing.');
        }

        // retry_count is shared with the job's automatic retries
        // Refuse here before a replay can push an already-exhausted log further
        if ($log->retry_count >= $maxRetries) {
            $log->update(['status' => 'permanent_failure']);

            $mailable = config('webhooks.permanent_failure_mailable');

            if (is_string($mailable) && $mailable !== '' && isset($tenant->email)) {
                Mail::to($tenant->email)->send(new $mailable($log));
            }

            throw new RuntimeException('Webhook exceeded retry limit.');
        }

        // Reuse the original bytes so the replayed signature always matches
        $rawPayload = $log->payload_raw ?? json_encode($log->payload);
        $signature = hash_hmac('sha256', $rawPayload, $secret);
        $jobClass = (string) config('webhooks.job', SendWebhookNotification::class);

        $jobClass::dispatch(
            $log->url,
            $log->payload,
            [$signatureHeader => $signature],
            $tenant,
            $endpoint,
            rawPayload: $rawPayload,
            logId: (string) $log->getKey(),
        );
    }

    /**
     * Resolve the owning tenant/vendor model for the given log row.
     *
     * WebhookLog::tenant() resolves the owning tenant/vendor via the
     * configured tenant_model + tenant_foreign_key (see WebhookLog and
     * config/webhooks.php). Fall back to a `vendor` relation if the host app
     * defines one under that name instead.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $log  The WebhookLog row to resolve a tenant for.
     * @param  string  $tenantKey  The FK column name used to associate the tenant.
     * @return \Illuminate\Database\Eloquent\Model|null
     */
    protected function resolveTenant(Model $log, string $tenantKey): ?Model
    {
        if (method_exists($log, 'tenant')) {
            $log->loadMissing('tenant');

            $tenant = $log->getRelation('tenant');

            if ($tenant) {
                return $tenant;
            }
        }

        if (method_exists($log, 'vendor')) {
            $log->loadMissing('vendor');

            return $log->getRelation('vendor');
        }

        return null;
    }
}
