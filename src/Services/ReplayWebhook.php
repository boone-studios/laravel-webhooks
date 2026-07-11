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

        $log->increment('retry_count');
        $log->update(['retried_at' => now()]);
        $log->refresh();

        if ($log->retry_count >= $maxRetries) {
            $log->update(['status' => 'permanent_failure']);

            $mailable = config('webhooks.permanent_failure_mailable');

            if (is_string($mailable) && $mailable !== '' && isset($tenant->email)) {
                Mail::to($tenant->email)->send(new $mailable($log));
            }

            throw new RuntimeException('Webhook exceeded retry limit.');
        }

        $signature = hash_hmac('sha256', json_encode($log->payload), $secret);
        $jobClass = (string) config('webhooks.job', SendWebhookNotification::class);

        $jobClass::dispatch(
            $log->url,
            $log->payload,
            [$signatureHeader => $signature],
            $tenant,
            $endpoint,
        );
    }

    protected function resolveTenant(Model $log, string $tenantKey): ?Model
    {
        if (method_exists($log, 'tenant') && $log->relationLoaded('tenant')) {
            return $log->getRelation('tenant');
        }

        if (method_exists($log, 'vendor')) {
            $log->loadMissing('vendor');

            return $log->getRelation('vendor');
        }

        if (method_exists($log, 'tenant')) {
            $log->loadMissing('tenant');

            return $log->getRelation('tenant');
        }

        return null;
    }
}
