<?php

namespace BooneStudios\Webhooks;

use Illuminate\Support\ServiceProvider;

class WebhooksServiceProvider extends ServiceProvider
{
    /**
     * Register the package's config and services into the container.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhooks.php', 'webhooks');

        $this->app->singleton(Services\WebhookDispatcher::class);
        $this->app->singleton(Services\ReplayWebhook::class);
    }

    /**
     * Bootstrap the package's views and publishable assets.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'webhooks');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/webhooks.php' => config_path('webhooks.php'),
            ], 'webhooks-config');

            $this->publishes([
                __DIR__.'/../database/migrations/create_webhook_tables.php.stub' => database_path('migrations/'.date('Y_m_d_His').'_create_webhook_tables.php'),
            ], 'webhooks-migrations');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/webhooks'),
            ], 'webhooks-views');
        }
    }
}
