<?php

declare(strict_types=1);

use Paykit\Contracts\Gateway;
use Paykit\Data\PaymentRequest;
use Paykit\Data\PaymentSession;
use Paykit\Data\WebhookEvent;
use Paykit\Facades\Paykit;
use Paykit\Gateways\Paymob\PaymobGateway;
use Paykit\PaykitManager;

it('uses paymob as the default driver', function () {
    expect(Paykit::getDefaultDriver())->toBe('paymob')
        ->and(config('paykit.default'))->toBe('paymob');
});

it('resolves drivers through the container', function () {
    expect(app('paykit'))->toBeInstanceOf(PaykitManager::class)
        ->and(app(PaykitManager::class))->toBeInstanceOf(PaykitManager::class)
        ->and(Paykit::gateway('paymob'))->toBeInstanceOf(PaymobGateway::class);
});

it('names an unknown driver clearly', function () {
    Paykit::gateway('notagateway');
})->throws(InvalidArgumentException::class, 'Driver [notagateway] not supported.');

it('lets an application register its own gateway', function () {
    Paykit::extend('fake', fn (): Gateway => new class implements Gateway
    {
        public function name(): string
        {
            return 'fake';
        }

        public function createPayment(PaymentRequest $request): PaymentSession
        {
            return new PaymentSession('fake', $request->reference, 'intent-1', null, 'https://example.test/pay', 'secret');
        }

        public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
        {
            throw new RuntimeException('Not used in this test.');
        }
    });

    expect(Paykit::gateway('fake')->name())->toBe('fake');
});
