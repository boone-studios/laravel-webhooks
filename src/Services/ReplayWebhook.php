<?php

namespace BooneStudios\Webhooks\Services;

use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class ReplayWebhook
{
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

        // retry_count is a single counter shared with SendWebhookNotification
        // (see that job's handle()): automatic queue retries and manual
        // replays both increment the same column via the job, so
        // config('webhooks.max_retries') caps the total number of attempts
        // across both paths. Refuse *before* dispatching so a log already at
        // the limit (e.g. from automatic failures) can't be replayed
        // further. The actual increment happens once, in the job itself,
        // when the replay attempt is actually executed.
        if ($log->retry_count >= $maxRetries) {
            $log->update(['status' => 'permanent_failure']);

            $mailable = config('webhooks.permanent_failure_mailable');

            if (is_string($mailable) && $mailable !== '' && isset($tenant->email)) {
                Mail::to($tenant->email)->send(new $mailable($log));
            }

            throw new RuntimeException('Webhook exceeded retry limit.');
        }

        // Reuse the exact bytes that were originally signed/sent (see
        // WebhookDispatcher::dispatch() and SendWebhookNotification), rather
        // than re-serializing the cast payload array, so the replayed
        // signature always matches what was canonically stored.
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

    protected function resolveTenant(Model $log, string $tenantKey): ?Model
    {
        // WebhookLog::tenant() resolves the owning tenant/vendor via the
        // configured tenant_model + tenant_foreign_key (see WebhookLog and
        // config/webhooks.php). Fall back to a `vendor` relation if the host
        // app defines one under that name instead.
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
