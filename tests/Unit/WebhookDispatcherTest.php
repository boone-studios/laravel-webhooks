<?php

use BooneStudios\Webhooks\Contracts\WebhookEventCatalog;
use BooneStudios\Webhooks\Jobs\SendWebhookNotification;
use BooneStudios\Webhooks\Models\WebhookEndpoint;
use BooneStudios\Webhooks\Services\WebhookDispatcher;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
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
        $table->string('secret');
        $table->json('events');
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();
    });

    config([
        'webhooks.endpoint_model' => WebhookEndpoint::class,
        'webhooks.tenant_foreign_key' => 'tenant_id',
        'webhooks.signature_header' => 'X-Webhook-Signature',
        'webhooks.event_catalog' => FakeEventCatalog::class,
        'webhooks.queue' => 'webhooks',
        'webhooks.delivery_timeout' => 10,
    ]);
});

class FakeTenant extends Model
{
    use HasUlids;

    protected $table = 'tenants';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

class FakeEventCatalog implements WebhookEventCatalog
{
    public function isImplemented(string $event): bool
    {
        return $event === 'order.created';
    }
}

test('dispatches jobs only to enabled endpoints subscribed to the event', function () {
    Bus::fake();

    $tenant = FakeTenant::create(['id' => (string) Str::ulid(), 'email' => 'ops@example.com']);

    $subscribed = WebhookEndpoint::create([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'url' => 'https://example.com/hooks',
        'secret' => 'secret',
        'events' => ['order.created'],
        'is_enabled' => true,
    ]);

    WebhookEndpoint::create([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'url' => 'https://example.com/disabled',
        'secret' => 'secret',
        'events' => ['order.created'],
        'is_enabled' => false,
    ]);

    app(WebhookDispatcher::class)->dispatch($tenant, 'order.created', [
        'event' => 'order.created',
    ]);

    Bus::assertDispatched(SendWebhookNotification::class, 1);
    Bus::assertDispatched(SendWebhookNotification::class, function (SendWebhookNotification $job) use ($subscribed) {
        return $job->url === $subscribed->url
            && $job->endpoint?->is($subscribed)
            && isset($job->headers['X-Webhook-Signature']);
    });
});

test('skips dispatch when the event is not implemented', function () {
    Bus::fake();

    $tenant = FakeTenant::create(['id' => (string) Str::ulid()]);

    WebhookEndpoint::create([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'url' => 'https://example.com/hooks',
        'secret' => 'secret',
        'events' => ['order.created'],
        'is_enabled' => true,
    ]);

    app(WebhookDispatcher::class)->dispatch($tenant, 'not.real', ['event' => 'not.real']);

    Bus::assertNothingDispatched();
});

test('queues webhook deliveries on the configured queue with a timeout', function () {
    $tenant = FakeTenant::create(['id' => (string) Str::ulid()]);
    $endpoint = WebhookEndpoint::create([
        'id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'url' => 'https://example.com/hooks',
        'secret' => 'secret',
        'events' => ['order.created'],
        'is_enabled' => true,
    ]);

    $job = new SendWebhookNotification(
        url: $endpoint->url,
        payload: ['event' => 'order.created'],
        headers: [],
        tenant: $tenant,
        endpoint: $endpoint,
    );

    expect($job->queue)->toBe('webhooks')
        ->and($job->timeout)->toBe(15);
});
