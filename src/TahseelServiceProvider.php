<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tahseel\Console\CheckCommand;
use Tahseel\Console\ManualExpireCommand;
use Tahseel\Console\ManualPruneProofsCommand;
use Tahseel\Console\SmokeCommand;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Http\Controllers\Manual\ManualPanelController;
use Tahseel\Http\Controllers\Manual\ManualProofController;
use Tahseel\Http\Controllers\Manual\ManualStatusController;
use Tahseel\Http\Controllers\WebhookController;
use Tahseel\Http\Middleware\AuthorizeManualPanel;
use Tahseel\Idempotency\CacheIdempotencyStore;
use Tahseel\Idempotency\NullIdempotencyStore;

final class TahseelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tahseel.php', 'tahseel');

        $this->app->singleton(TahseelManager::class, static fn (Application $app): TahseelManager => new TahseelManager($app));

        $this->app->alias(TahseelManager::class, 'tahseel');

        $this->app->singleton(IdempotencyStore::class, static function (Application $app): IdempotencyStore {
            $config = $app->make(ConfigRepository::class);

            if (! (bool) $config->get('tahseel.idempotency.enabled', true)) {
                return new NullIdempotencyStore;
            }

            $store = $config->get('tahseel.idempotency.store');
            $manager = $app->make(CacheManager::class);
            $cache = is_string($store) && $store !== '' ? $manager->store($store) : $manager->store();

            return new CacheIdempotencyStore($cache);
        });

        $this->app->singleton(ManualPayments::class, static fn (Application $app): ManualPayments => new ManualPayments(
            $app->make(Dispatcher::class),
            (array) $app->make(ConfigRepository::class)->get('tahseel.drivers.manual', []),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            if (class_exists(AboutCommand::class)) {
                AboutCommand::add('Tahseel', static function (): array {
                    $config = app(ConfigRepository::class);

                    return [
                        'Default gateway' => $config->get('tahseel.default', 'paymob'),
                        'Webhooks' => (bool) $config->get('tahseel.webhooks.enabled', true) ? 'enabled' : 'disabled',
                    ];
                });
            }

            $this->publishes([
                __DIR__.'/../config/tahseel.php' => $this->app->configPath('tahseel.php'),
            ], 'tahseel-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'tahseel-migrations');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/tahseel'),
            ], 'tahseel-views');

            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->langPath('vendor/tahseel'),
            ], 'tahseel-lang');

            $this->commands([
                CheckCommand::class,
                SmokeCommand::class,
                ManualExpireCommand::class,
                ManualPruneProofsCommand::class,
            ]);
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'tahseel');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'tahseel');

        $this->registerWebhookRoute();
        $this->registerManualRoutes();
    }

    /**
     * The manual driver's two sides: the customer submitting proof, and the
     * merchant's panel. The panel is registered only when the application names
     * the Gate ability that guards it, so an unconfigured install exposes
     * nothing that can move money.
     */
    private function registerManualRoutes(): void
    {
        $config = (array) $this->app->make(ConfigRepository::class)->get('tahseel.drivers.manual', []);

        if (! (bool) ($config['enabled'] ?? true)) {
            return;
        }

        $proofPath = trim((string) ($config['proof_path'] ?? 'tahseel/manual'), '/');
        $proofMiddleware = $config['proof_middleware'] ?? ['web'];

        Route::post($proofPath.'/{reference}/proof', ManualProofController::class)
            ->where('reference', '[A-Za-z0-9\-]+')
            ->middleware(is_array($proofMiddleware) ? $proofMiddleware : [])
            ->name('tahseel.manual.proof');

        if ((bool) ($config['status']['enabled'] ?? false)) {
            Route::get($proofPath.'/{reference}/status', ManualStatusController::class)
                ->where('reference', '[A-Za-z0-9\-]+')
                ->middleware(is_array($proofMiddleware) ? $proofMiddleware : [])
                ->name('tahseel.manual.status');
        }

        $panel = is_array($config['panel'] ?? null) ? $config['panel'] : [];
        $ability = $panel['ability'] ?? null;

        if (! (bool) ($panel['enabled'] ?? true) || ! is_string($ability) || trim($ability) === '') {
            return;
        }

        $panelPath = trim((string) ($panel['path'] ?? 'tahseel/manual/panel'), '/');
        $middleware = is_array($panel['middleware'] ?? null) ? $panel['middleware'] : ['web'];
        $middleware[] = AuthorizeManualPanel::class;

        Route::prefix($panelPath)
            ->name('tahseel.manual.panel.')
            ->middleware($middleware)
            ->group(function () use ($panel, $config): void {
                Route::get('/', [ManualPanelController::class, 'index'])->name('index');
                if ((bool) ($panel['export'] ?? false)) {
                    Route::get('export', [ManualPanelController::class, 'export'])->name('export');
                }

                if ((bool) ($config['audit']['enabled'] ?? false)) {
                    Route::get('{reference}/history', [ManualPanelController::class, 'history'])
                        ->where('reference', '[A-Za-z0-9\-]+')->name('history');
                }

                Route::post('{reference}/approve', [ManualPanelController::class, 'approve'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('approve');
                Route::post('{reference}/reject', [ManualPanelController::class, 'reject'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('reject');
                Route::post('{reference}/reopen', [ManualPanelController::class, 'reopen'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('reopen');
                Route::get('{reference}/proof', [ManualPanelController::class, 'proof'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('proof');
            });
    }

    private function registerWebhookRoute(): void
    {
        if (! (bool) $this->app->make(ConfigRepository::class)->get('tahseel.webhooks.enabled', true)) {
            return;
        }

        $path = (string) $this->app->make(ConfigRepository::class)->get('tahseel.webhooks.path', 'tahseel/webhooks/{gateway}');
        $middleware = $this->app->make(ConfigRepository::class)->get('tahseel.webhooks.middleware', []);

        Route::post($path, WebhookController::class)
            ->middleware(is_array($middleware) ? $middleware : [])
            ->name('tahseel.webhook');
    }
}
