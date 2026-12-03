<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\RefundRequest;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Facades\Tahseel;
use Tahseel\Gateways\Moyasar\MoyasarGateway;

function moyasarRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-2048',
        amount: Money::of('500.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678', email: 'ahmed@example.com'),
        description: 'Order ORDER-2048',
        extras: $overrides['extras'] ?? ['card' => [
            'name' => 'Ahmed Elbanby',
            'number' => '4201320000000010',
            'month' => 11,
            'year' => 2030,
            'cvc' => '123',
        ]],
        method: $overrides['method'] ?? null,
    );
}

function moyasarFixture(string $fixture): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/moyasar/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}

it('resolves the moyasar driver by name', function () {
    expect(Tahseel::gateway('moyasar'))->toBeInstanceOf(MoyasarGateway::class)
        ->and(Tahseel::gateway('moyasar')->name())->toBe('moyasar');
});

it('creates a card payment and returns the 3DS challenge url', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-initiated.json'), 200),
    ]);

    $session = Tahseel::gateway('moyasar')->createPayment(moyasarRequest());

    expect($session->gateway)->toBe('moyasar')
        ->and($session->reference)->toBe('ORDER-2048')
        ->and($session->intentionId)->toBe('3fa85f64-5717-4562-b3fc-2c963f66afa6')
        ->and($session->checkoutUrl)->toBe('https://api.moyasar.com/v1/transaction_auths/abc123/form');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.moyasar.com/v1/payments'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sk_test_moyasar_secret:'))
            && $request['amount'] === 50000
            && $request['currency'] === 'SAR'
            && $request['callback_url'] === 'https://example.test/checkout/done'
            && $request['metadata']['reference'] === 'ORDER-2048'
            && is_string($request['given_id'])
            && $request['source']['type'] === 'creditcard'
            && $request['source']['number'] === '4201320000000010'
            && $request['source']['month'] === 11
            && $request['source']['cvc'] === '123';
    });
});

it('lets the merchant choose the given_id, Moyasar adopts it as the payment id', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-initiated.json'), 200),
    ]);

    $request = moyasarRequest();
    $extras = $request->extras;
    $extras['given_id'] = '11111111-2222-4333-8444-555555555555';

    Tahseel::gateway('moyasar')->createPayment(new PaymentRequest(
        reference: 'ORDER-2048',
        amount: Money::of('500.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678'),
        extras: $extras,
    ));

    Http::assertSent(fn (Request $request): bool => $request['given_id'] === '11111111-2222-4333-8444-555555555555');
});

it('sends minor units, so a fractional amount stays exact', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-initiated.json'), 200),
    ]);

    $request = moyasarRequest();

    Tahseel::gateway('moyasar')->createPayment(new PaymentRequest(
        reference: 'ORDER-2049',
        amount: Money::minor(19950, 'SAR'),
        customer: $request->customer,
        extras: $request->extras,
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === 19950);
});

it('needs the card the customer entered', function () {
    expect(fn () => Tahseel::gateway('moyasar')->createPayment(new PaymentRequest(
        reference: 'ORDER-2049',
        amount: Money::of('500.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678'),
    )))->toThrow(InvalidPaymentRequestException::class);
});

it('rejects a card number that is not the documented 16-19 digits', function () {
    expect(fn () => Tahseel::gateway('moyasar')->createPayment(new PaymentRequest(
        reference: 'ORDER-2049',
        amount: Money::of('500.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678'),
        extras: ['card' => ['name' => 'Ahmed Elbanby', 'number' => '4201 3200 0000 0010', 'month' => 11, 'year' => 2030, 'cvc' => '123']],
    )))->toThrow(InvalidPaymentRequestException::class);
});

it('creates an STC Pay payment from the customer mobile, no redirect url', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response([
            'id' => '4bb96f75-6828-5672-c4gd-3d074g77bgb7',
            'status' => 'initiated',
            'amount' => 50000,
            'currency' => 'SAR',
            'metadata' => ['reference' => 'ORDER-2048'],
            'source' => ['type' => 'stcpay', 'mobile' => '0512345678', 'transaction_url' => null],
        ], 200),
    ]);

    $session = Tahseel::gateway('moyasar')->createPayment(moyasarRequest([
        'method' => 'stcpay',
        'extras' => ['mobile' => '0512345678'],
    ]));

    expect($session->checkoutUrl)->toBeNull()
        ->and($session->intentionId)->toBe('4bb96f75-6828-5672-c4gd-3d074g77bgb7');

    Http::assertSent(fn (Request $request): bool => $request['source']['type'] === 'stcpay'
        && $request['source']['mobile'] === '0512345678');
});

it('rejects a malformed STC Pay mobile', function () {
    expect(fn () => Tahseel::gateway('moyasar')->createPayment(moyasarRequest([
        'method' => 'stcpay',
        'extras' => ['mobile' => '12345'],
    ])))->toThrow(InvalidPaymentRequestException::class);
});

it('demands a callback url', function () {
    config()->set('tahseel.drivers.moyasar.callback_url', null);

    expect(fn () => Tahseel::gateway('moyasar')->createPayment(moyasarRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without a secret key', function () {
    config()->set('tahseel.drivers.moyasar.secret_key', null);

    expect(fn () => Tahseel::gateway('moyasar')->createPayment(moyasarRequest()))
        ->toThrow(ConfigurationException::class);
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response(['type' => 'authentication_error', 'message' => 'Invalid credentials', 'errors' => null], 401),
    ]);

    try {
        Tahseel::gateway('moyasar')->createPayment(moyasarRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(401)
            ->and($exception->gateway)->toBe('moyasar');
    }
});

it('fetches a payment server-side after the callback', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-paid.json'), 200),
    ]);

    $result = Tahseel::gateway('moyasar')->fetchPaymentStatus('3fa85f64-5717-4562-b3fc-2c963f66afa6');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('3fa85f64-5717-4562-b3fc-2c963f66afa6')
        ->and($result->orderId)->toBe('ORDER-2048')
        ->and($result->amount->minor)->toBe(50000)
        ->and($result->amount->currency)->toBe('SAR');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.moyasar.com/v1/payments/3fa85f64-5717-4562-b3fc-2c963f66afa6'
        && $request->method() === 'GET');
});

it('verifies the echoed secret token and normalises a paid payment', function () {
    $event = Tahseel::gateway('moyasar')->verifyAndParseWebhook(moyasarFixture('webhook-payment-paid.json'));

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('3fa85f64-5717-4562-b3fc-2c963f66afa6')
        ->and($event->reference)->toBe('ORDER-2048')
        ->and($event->amount->minor)->toBe(50000)
        ->and($event->amount->currency)->toBe('SAR')
        ->and($event->createdAt)->toBe('2026-12-03T20:01:11.000Z');
});

it('rejects a wrong or missing secret token', function () {
    $payload = moyasarFixture('webhook-payment-paid.json');
    $payload['secret_token'] = 'not_the_token';

    expect(fn () => Tahseel::gateway('moyasar')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);

    unset($payload['secret_token']);

    expect(fn () => Tahseel::gateway('moyasar')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the shared secret token for webhooks', function () {
    config()->set('tahseel.drivers.moyasar.webhook_secret', null);

    expect(fn () => Tahseel::gateway('moyasar')->verifyAndParseWebhook(moyasarFixture('webhook-payment-paid.json')))
        ->toThrow(ConfigurationException::class);
});

it('maps a refunded payment to refunded', function () {
    $event = Tahseel::gateway('moyasar')->verifyAndParseWebhook(moyasarFixture('webhook-payment-refunded.json'));

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->reference)->toBe('ORDER-2048')
        ->and($event->amount->minor)->toBe(50000);
});

it('refuses an event type it does not handle, even with the right token', function () {
    $payload = moyasarFixture('webhook-payment-paid.json');
    $payload['type'] = 'card_auth_authenticated';

    expect(fn () => Tahseel::gateway('moyasar')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds synchronously and reports refunded', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-refunded.json'), 200),
    ]);

    $result = Tahseel::gateway('moyasar')->refund(new RefundRequest(
        transactionId: '3fa85f64-5717-4562-b3fc-2c963f66afa6',
        orderId: 'ORDER-2048',
        amount: Money::of('500.00', 'SAR'),
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('3fa85f64-5717-4562-b3fc-2c963f66afa6')
        ->and($result->orderId)->toBe('ORDER-2048');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.moyasar.com/v1/payments/3fa85f64-5717-4562-b3fc-2c963f66afa6/refund'
        && $request['amount'] === 50000);
});

it('sends no amount for a full refund', function () {
    Http::fake([
        'api.moyasar.com/*' => Http::response($this->fixture('moyasar/payment-refunded.json'), 200),
    ]);

    Tahseel::gateway('moyasar')->refund(new RefundRequest(transactionId: '3fa85f64-5717-4562-b3fc-2c963f66afa6'));

    Http::assertSent(fn (Request $request): bool => $request->data() === []);
});

it('needs the payment id for a refund', function () {
    expect(fn () => Tahseel::gateway('moyasar')->refund(new RefundRequest(orderId: 'ORDER-2048', amount: Money::of('500.00', 'SAR'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
