<?php

declare(strict_types=1);

use Tahseel\Contracts\Gateway;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Facades\Tahseel;

function smokeDriver(bool $fails = false): Gateway
{
    return new class($fails) implements Gateway
    {
        public ?PaymentRequest $request = null;

        public function __construct(private bool $fails) {}

        public function name(): string
        {
            return 'smoke-fake';
        }

        public function createPayment(PaymentRequest $request): PaymentSession
        {
            $this->request = $request;

            if ($this->fails) {
                throw GatewayException::fromResponse('smoke-fake', 'create payment', 401, ['detail' => 'Invalid API key']);
            }

            return new PaymentSession(
                gateway: 'smoke-fake',
                reference: $request->reference,
                intentionId: 'sess_123',
                orderId: 'ord_9',
                checkoutUrl: 'https://sandbox.example.test/pay/123',
            );
        }

        public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
        {
            throw GatewayException::invalidResponse('smoke-fake', 'webhook');
        }
    };
}

it('starts one payment and prints where to send the payer', function () {
    $driver = smokeDriver();
    Tahseel::extend('smoke-fake', static fn (): Gateway => $driver);
    config()->set('tahseel.default', 'smoke-fake');
    config()->set('tahseel.drivers.smoke-fake', ['base_url' => 'https://sandbox.example.test', 'currency' => 'EGP']);

    $this->artisan('tahseel:smoke')
        ->assertExitCode(0)
        ->expectsOutputToContain('https://sandbox.example.test/pay/123')
        ->expectsOutputToContain('Nothing was charged')
        ->expectsOutputToContain('tahseel/webhooks/smoke-fake');

    expect($driver->request)->not->toBeNull()
        ->and($driver->request->reference)->toStartWith('SMOKE-')
        ->and($driver->request->amount->minor)->toBe(100);
});

it('asks for the amount and method it was given', function () {
    $driver = smokeDriver();
    Tahseel::extend('smoke-fake', static fn (): Gateway => $driver);
    config()->set('tahseel.default', 'smoke-fake');
    config()->set('tahseel.drivers.smoke-fake', ['base_url' => 'https://sandbox.example.test']);

    $this->artisan('tahseel:smoke', ['--amount' => '25.50', '--method' => 'wallet'])->assertExitCode(0);

    expect($driver->request->amount->minor)->toBe(2550)
        ->and($driver->request->method)->toBe('wallet');
});

it('stops before calling a driver that is missing keys', function () {
    config()->set('tahseel.drivers.paymob.secret_key', null);

    $this->artisan('tahseel:smoke', ['--gateway' => 'paymob'])
        ->assertExitCode(1)
        ->expectsOutputToContain('PAYMOB_SECRET_KEY');
});

it('reports the gateway error instead of pretending it passed', function () {
    $driver = smokeDriver(fails: true);
    Tahseel::extend('smoke-fake', static fn (): Gateway => $driver);
    config()->set('tahseel.default', 'smoke-fake');
    config()->set('tahseel.drivers.smoke-fake', ['base_url' => 'https://sandbox.example.test']);

    $this->artisan('tahseel:smoke')
        ->assertExitCode(1)
        ->expectsOutputToContain('HTTP 401')
        ->expectsOutputToContain('Nothing was charged');
});

it('warns when the endpoint does not look like a test host', function () {
    $driver = smokeDriver();
    Tahseel::extend('smoke-fake', static fn (): Gateway => $driver);
    config()->set('tahseel.default', 'smoke-fake');
    config()->set('tahseel.drivers.smoke-fake', ['base_url' => 'https://api.merchant.example.com']);

    $this->artisan('tahseel:smoke')
        ->assertExitCode(0)
        ->expectsOutputToContain('does not look like a test host');
});
