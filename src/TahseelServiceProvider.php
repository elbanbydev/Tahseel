<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tahseel\Console\CheckCommand;
use Tahseel\Console\SmokeCommand;
use Tahseel\Http\Controllers\WebhookController;

final class TahseelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tahseel.php', 'tahseel');

        $this->app->singleton(TahseelManager::class, static fn (Application $app): TahseelManager => new TahseelManager($app));

        $this->app->alias(TahseelManager::class, 'tahseel');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/tahseel.php' => $this->app->configPath('tahseel.php'),
            ], 'tahseel-config');

            $this->commands([
                CheckCommand::class,
                SmokeCommand::class,
            ]);
        }

        $this->registerWebhookRoute();
    }

    private function registerWebhookRoute(): void
    {
        if (! (bool) $this->app['config']->get('tahseel.webhooks.enabled', true)) {
            return;
        }

        $path = (string) $this->app['config']->get('tahseel.webhooks.path', 'tahseel/webhooks/{gateway}');
        $middleware = $this->app['config']->get('tahseel.webhooks.middleware', []);

        Route::post($path, WebhookController::class)
            ->middleware(is_array($middleware) ? $middleware : [])
            ->name('tahseel.webhook');
    }
}
