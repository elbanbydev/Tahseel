<?php

declare(strict_types=1);

use Tahseel\Contracts\Gateway;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Paymob\PaymobGateway;
use Tahseel\TahseelManager;

it('uses paymob as the default driver', function () {
    expect(Tahseel::getDefaultDriver())->toBe('paymob')
        ->and(config('tahseel.default'))->toBe('paymob');
});

it('resolves drivers through the container', function () {
    expect(app('tahseel'))->toBeInstanceOf(TahseelManager::class)
        ->and(app(TahseelManager::class))->toBeInstanceOf(TahseelManager::class)
        ->and(Tahseel::gateway('paymob'))->toBeInstanceOf(PaymobGateway::class);
});

it('names an unknown driver clearly', function () {
    Tahseel::gateway('notagateway');
})->throws(InvalidArgumentException::class, 'Driver [notagateway] not supported.');

it('lets an application register its own gateway', function () {
    Tahseel::extend('fake', fn (): Gateway => new class implements Gateway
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

    expect(Tahseel::gateway('fake')->name())->toBe('fake');
});
