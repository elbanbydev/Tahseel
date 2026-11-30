<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tahseel\Console\CheckCommand;
use Tahseel\Console\ManualExpireCommand;
use Tahseel\Console\ManualPatternsCommand;
use Tahseel\Console\SmokeCommand;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Gateways\Manual\KnownPatterns;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Gateways\Manual\PatternTransferParser;
use Tahseel\Gateways\Manual\TransferMatcher;
use Tahseel\Gateways\Manual\TransferParser;
use Tahseel\Http\Controllers\Manual\ManualIncomingController;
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
        $this->registerMatcher();

        $this->mergeConfigFrom(__DIR__.'/../config/tahseel.php', 'tahseel');

        $this->app->singleton(TahseelManager::class, static fn (Application $app): TahseelManager => new TahseelManager($app));

        $this->app->alias(TahseelManager::class, 'tahseel');

        $this->app->singleton(IdempotencyStore::class, static function (Application $app): IdempotencyStore {
            if (! (bool) $app['config']->get('tahseel.idempotency.enabled', true)) {
                return new NullIdempotencyStore;
            }

            $store = $app['config']->get('tahseel.idempotency.store');
            $cache = is_string($store) && $store !== '' ? $app['cache']->store($store) : $app['cache']->store();

            return new CacheIdempotencyStore($cache);
        });

        $this->app->singleton(ManualPayments::class, static fn (Application $app): ManualPayments => new ManualPayments(
            $app['events'],
            (array) $app['config']->get('tahseel.drivers.manual', []),
        ));
    }

    private function registerMatcher(): void
    {
        $this->app->singleton(TransferParser::class, static function (Application $app): TransferParser {
            $incoming = (array) $app['config']->get('tahseel.drivers.manual.incoming', []);

            /** @var list<array{regex: string, method?: string|null}> $patterns */
            $patterns = array_values((array) ($incoming['patterns'] ?? []));
            /** @var list<string> $ignore */
            $ignore = array_values((array) ($incoming['ignore'] ?? []));

            /** @var list<string> $presets */
            $presets = array_values(array_map(strval(...), (array) ($incoming['presets'] ?? [])));

            if ($presets !== []) {
                $patterns = [...$patterns, ...KnownPatterns::select($presets)];
                $ignore = [...$ignore, ...KnownPatterns::ignore()];
            }

            return new PatternTransferParser($patterns, $ignore);
        });

        $this->app->singleton(TransferMatcher::class, static fn (Application $app): TransferMatcher => new TransferMatcher(
            $app->make(TransferParser::class),
            $app->make(ManualPayments::class),
            (bool) $app['config']->get('tahseel.drivers.manual.incoming.auto_approve', false),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/tahseel.php' => $this->app->configPath('tahseel.php'),
            ], 'tahseel-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'tahseel-migrations');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/tahseel'),
            ], 'tahseel-views');

            $this->commands([
                CheckCommand::class,
                SmokeCommand::class,
                ManualExpireCommand::class,
                ManualPatternsCommand::class,
            ]);
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'tahseel');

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
        $config = (array) $this->app['config']->get('tahseel.drivers.manual', []);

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

        $incoming = is_array($config['incoming'] ?? null) ? $config['incoming'] : [];

        if ((bool) ($incoming['enabled'] ?? false) && trim((string) ($incoming['secret'] ?? '')) !== '') {
            $incomingMiddleware = $incoming['middleware'] ?? ['api', 'throttle:60,1'];

            Route::post(trim((string) ($incoming['path'] ?? 'tahseel/manual/incoming'), '/'), ManualIncomingController::class)
                ->middleware(is_array($incomingMiddleware) ? $incomingMiddleware : [])
                ->name('tahseel.manual.incoming');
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

                if ((bool) ($panel['bulk_approve'] ?? false)) {
                    Route::post('approve-matched', [ManualPanelController::class, 'approveMatched'])->name('approve-matched');
                }

                if ((bool) ($config['audit']['enabled'] ?? false)) {
                    Route::get('{reference}/history', [ManualPanelController::class, 'history'])
                        ->where('reference', '[A-Za-z0-9\-]+')->name('history');
                }

                Route::post('{reference}/approve', [ManualPanelController::class, 'approve'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('approve');
                Route::post('{reference}/reject', [ManualPanelController::class, 'reject'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('reject');
                Route::get('{reference}/proof', [ManualPanelController::class, 'proof'])
                    ->where('reference', '[A-Za-z0-9\-]+')->name('proof');
            });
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
