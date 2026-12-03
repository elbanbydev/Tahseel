<?php

declare(strict_types=1);

it('passes when every configured driver has its keys', function () {
    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('Every configured driver has the keys it needs.');
});

it('fails and names the env variable when a configured driver is missing a key', function () {
    config()->set('tahseel.drivers.fawry.secure_key', null);

    $this->artisan('tahseel:check')
        ->assertExitCode(1)
        ->expectsOutputToContain('FAWRY_SECURE_KEY');
});

it('fails when the default gateway has no keys at all', function () {
    config()->set('tahseel.drivers.paymob', []);

    $this->artisan('tahseel:check')->assertExitCode(1);
});

it('reports a driver nobody configured without failing the command', function () {
    config()->set('tahseel.drivers.fawry', []);

    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('not configured');
});

it('warns when a gateway URL is not HTTPS without failing the command', function () {
    config()->set('tahseel.drivers.fawry.base_url', 'http://www.atfawry.com');

    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('not HTTPS');
});

it('warns when idempotency sits on a volatile cache store', function () {
    config()->set('cache.stores.volatile', ['driver' => 'array']);
    config()->set('tahseel.idempotency.store', 'volatile');

    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('second payment');
});

it('warns when manual receipts would land on the public disk', function () {
    config()->set('tahseel.drivers.manual.proof.disk', 'public');

    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('public');
});

it('warns when production would receive callbacks over plain HTTP', function () {
    config()->set('app.url', 'http://shop.example');
    app()->detectEnvironment(static fn (): string => 'production');

    $this->artisan('tahseel:check')
        ->assertExitCode(0)
        ->expectsOutputToContain('APP_URL is not HTTPS');
});
