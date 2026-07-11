<?php

use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use BooneStudios\Webhooks\Mail\WebhookPermanentFailure;
use BooneStudios\Webhooks\Models\WebhookEndpoint;
use BooneStudios\Webhooks\Models\WebhookLog;
use BooneStudios\Webhooks\Services\ReplayWebhook;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    Schema::create('tenants', function (Blueprint $table) {
        $table->ulid('id')->primary();
        $table->string('email')->nullable();
        $table->timestamps();
    });

    Schema::create('webhook_endpoints', function (Blueprint $table) {
        $table->ulid('id')->primary();
        $table->string('tenant_id');
        $table->string('name')->nullable();
        $table->string('url');
        $table->string('secret')->nullable();
        $table->json('events');
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();
    });

    Schema::create('webhook_logs', function (Blueprint $table) {
        $table->ulid('id')->primary();
        $table->string('tenant_id');
        $table->foreignUlid('webhook_endpoint_id')->nullable()->constrained('webhook_endpoints')->nullOnDelete();
        $table->string('event');
        $table->json('payload');
        $table->text('payload_raw')->nullable();
        $table->string('url');
        $table->string('status')->nullable();
        $table->integer('http_code')->nullable();
        $table->text('response')->nullable();
        $table->unsignedSmallInteger('retry_count')->default(0);
        $table->timestamp('delivered_at')->nullable();
        $table->timestamp('retried_at')->nullable();
        $table->timestamps();
    });

    config([
        'webhooks.endpoint_model' => WebhookEndpoint::class,
        'webhooks.log_model' => WebhookLog::class,
        'webhooks.tenant_model' => FakeWebhookTenant::class,
        'webhooks.tenant_foreign_key' => 'tenant_id',
        'webhooks.signature_header' => 'X-Webhook-Signature',
        'webhooks.queue' => 'webhooks',
        'webhooks.delivery_timeout' => 10,
        'webhooks.max_retries' => 3,
        'webhooks.tries' => 5,
        'webhooks.backoff' => [1, 1, 1],
        'webhooks.permanent_failure_mailable' => WebhookPermanentFailure::class,
    ]);

    Mail::fake();
});

class FakeWebhookTenant extends Model
{
    use HasUlids;

    protected $table = 'tenants';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

function makeTenantAndEndpoint(array $endpointOverrides = []): array
{
    $tenant = FakeWebhookTenant::create(['id' => (string) Str::ulid(), 'email' => 'ops@example.com']);

    $endpoint = WebhookEndpoint::create(array_merge([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'url' => 'https://example.com/hooks',
        'secret' => 'shh-its-a-secret',
        'events' => ['order.created'],
        'is_enabled' => true,
    ], $endpointOverrides));

    return [$tenant, $endpoint];
}

function makeLog(Model $tenant, WebhookEndpoint $endpoint, array $overrides = []): WebhookLog
{
    $payload = ['event' => 'order.created', 'order_id' => 123];
    $rawPayload = json_encode($payload);

    return WebhookLog::create(array_merge([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'webhook_endpoint_id' => $endpoint->id,
        'event' => 'order.created',
        'payload' => $payload,
        'payload_raw' => $rawPayload,
        'url' => $endpoint->url,
        'status' => 'failed',
        'retry_count' => 0,
    ], $overrides));
}

test('replay does not throw for a valid log, endpoint, and secret', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    [$tenant, $endpoint] = makeTenantAndEndpoint();
    $log = makeLog($tenant, $endpoint);

    app(ReplayWebhook::class)->replay($log);

    $log->refresh();

    expect($log->status)->toBe('success')
        ->and($log->retry_count)->toBe(1);
});

test('replay reuses the same log row instead of creating a new one', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    [$tenant, $endpoint] = makeTenantAndEndpoint();
    $log = makeLog($tenant, $endpoint);

    app(ReplayWebhook::class)->replay($log);

    expect(WebhookLog::count())->toBe(1);
});

test('signature is computed from the exact bytes sent as the request body', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    [$tenant, $endpoint] = makeTenantAndEndpoint();
    $log = makeLog($tenant, $endpoint);

    app(ReplayWebhook::class)->replay($log);

    Http::assertSent(function ($request) use ($endpoint) {
        $expectedSignature = hash_hmac('sha256', $request->body(), $endpoint->secret);

        return $request->header('X-Webhook-Signature')[0] === $expectedSignature;
    });
});

test('job exhausting automatic retries ends up with exactly one permanent_failure log and sends the mailable', function () {
    config(['webhooks.max_retries' => 100, 'webhooks.tries' => 3]);

    Http::fake(['*' => Http::response('server error', 500)]);

    [$tenant, $endpoint] = makeTenantAndEndpoint();

    $job = new SendWebhookNotification(
        url: $endpoint->url,
        payload: ['event' => 'order.created'],
        headers: ['X-Webhook-Signature' => 'sig'],
        tenant: $tenant,
        endpoint: $endpoint,
    );

    for ($attempt = 1; $attempt <= $job->tries; $attempt++) {
        try {
            $job->handle();
        } catch (\Throwable) {
            // Expected: every attempt fails while the endpoint 500s.
        }
    }

    // Simulates the queue worker calling failed() once $tries is exhausted.
    $job->failed(new \RuntimeException('exhausted'));

    expect(WebhookLog::count())->toBe(1);

    $log = WebhookLog::first();

    expect($log->status)->toBe('permanent_failure');

    // WebhookPermanentFailure implements ShouldQueue, so Mail::fake() records
    // it as queued rather than sent.
    Mail::assertQueued(WebhookPermanentFailure::class, function (WebhookPermanentFailure $mail) use ($log) {
        return $mail->log->is($log);
    });
});

test('missing endpoint secret still creates a visible log row instead of only logging a warning', function () {
    [$tenant, $endpoint] = makeTenantAndEndpoint(['secret' => null]);

    $job = new SendWebhookNotification(
        url: $endpoint->url,
        payload: ['event' => 'order.created'],
        headers: [],
        tenant: $tenant,
        endpoint: $endpoint,
    );

    $job->handle();

    expect(WebhookLog::count())->toBe(1);

    $log = WebhookLog::first();

    expect($log->status)->toBe('misconfigured');
});

test('manual replays are capped so total attempts across automatic failures and replays never exceed max_retries', function () {
    config(['webhooks.max_retries' => 3]);

    Http::fake(['*' => Http::response('ok', 200)]);

    [$tenant, $endpoint] = makeTenantAndEndpoint();
    $log = makeLog($tenant, $endpoint, ['retry_count' => 2]);

    // One automatic failure already happened (retry_count starts at 2), so
    // only 1 more attempt (manual or automatic) should be permitted before
    // the shared counter hits max_retries = 3.
    app(ReplayWebhook::class)->replay($log);

    $log->refresh();
    expect($log->retry_count)->toBe(3);

    expect(fn () => app(ReplayWebhook::class)->replay($log))
        ->toThrow(RuntimeException::class);

    $log->refresh();
    expect($log->status)->toBe('permanent_failure');
});
