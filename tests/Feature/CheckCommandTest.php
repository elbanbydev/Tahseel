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
