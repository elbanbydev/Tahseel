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
use Tahseel\Gateways\MercadoPago\MercadoPagoGateway;

function mercadopagoRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-4112',
        amount: Money::of('850.50', 'BRL'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+5511987654321', email: 'ahmed@example.com'),
        description: $overrides['description'] ?? 'Order ORDER-4112',
    );
}

function mercadopagoFixture(string $fixture): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/mercadopago/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The documented x-signature: "ts=<ms>,v1=<hmac-sha256 hex of the
 * manifest>"; the manifest is "id:{data.id};request-id:{x-request-id};ts:{ts};"
 * with the data.id lowercased and absent values dropping their pair.
 */
function mercadopagoSignatureHeaders(string $dataId, ?int $ts = null, string $requestId = 'req_test_123', string $secret = 'test_mercadopago_webhook_secret'): array
{
    $ts ??= (int) (microtime(true) * 1000);
    $manifest = 'id:'.strtolower($dataId).';'.($requestId !== '' ? 'request-id:'.$requestId.';' : '').'ts:'.$ts.';';

    return [
        'x-signature' => 'ts='.$ts.',v1='.hash_hmac('sha256', $manifest, $secret),
        'x-request-id' => $requestId,
    ];
}

it('resolves the mercadopago driver by name', function () {
    expect(Tahseel::gateway('mercadopago'))->toBeInstanceOf(MercadoPagoGateway::class)
        ->and(Tahseel::gateway('mercadopago')->name())->toBe('mercadopago');
});

it('creates a preference and returns the hosted init_point', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/preference-created.json'), 201),
    ]);

    $session = Tahseel::gateway('mercadopago')->createPayment(mercadopagoRequest());

    expect($session->gateway)->toBe('mercadopago')
        ->and($session->reference)->toBe('ORDER-4112')
        ->and($session->intentionId)->toBe('1234567890-abc1234d-5678-90ef-ghij-klmnopqrstuv')
        ->and($session->checkoutUrl)->toBe('https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=1234567890-abc1234d');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.mercadopago.com/checkout/preferences'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer TEST-mercadopago-access-token')
            && $request['external_reference'] === 'ORDER-4112'
            && $request['items'][0]['unit_price'] === 850.5
            && $request['items'][0]['currency_id'] === 'BRL'
            && $request['items'][0]['quantity'] === 1
            && $request['back_urls']['success'] === 'https://example.test/checkout/done'
            && $request['auto_return'] === 'approved'
            && $request['payer']['email'] === 'ahmed@example.com'
            && $request['payer']['surname'] === 'Elbanby';
    });
});

it('sends major units with decimals, the documented convention here', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/preference-created.json'), 201),
    ]);

    Tahseel::gateway('mercadopago')->createPayment(new PaymentRequest(
        reference: 'ORDER-4113',
        amount: Money::minor(1999, 'BRL'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+5511987654321'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['items'][0]['unit_price'] === 19.99);
});

it('bounds the preference validity window when an expiration is given', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/preference-created.json'), 201),
    ]);

    Tahseel::gateway('mercadopago')->createPayment(new PaymentRequest(
        reference: 'ORDER-4114',
        amount: Money::of('850.50', 'BRL'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+5511987654321'),
        expirationSeconds: 3600,
    ));

    Http::assertSent(fn (Request $request): bool => $request['expires'] === true
        && is_string($request['expiration_date_from'])
        && is_string($request['expiration_date_to']));
});

it('demands a return url', function () {
    config()->set('tahseel.drivers.mercadopago.success_url', null);

    expect(fn () => Tahseel::gateway('mercadopago')->createPayment(mercadopagoRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without an access token', function () {
    config()->set('tahseel.drivers.mercadopago.access_token', null);

    expect(fn () => Tahseel::gateway('mercadopago')->createPayment(mercadopagoRequest()))
        ->toThrow(ConfigurationException::class);
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response(['message' => 'invalid access token', 'error' => 'unauthorized', 'status' => 401], 401),
    ]);

    try {
        Tahseel::gateway('mercadopago')->createPayment(mercadopagoRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(401)
            ->and($exception->gateway)->toBe('mercadopago');
    }
});

it('fetches the payment as the documented source of truth', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/payment-approved.json'), 200),
    ]);

    $result = Tahseel::gateway('mercadopago')->fetchPaymentStatus('999999999');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('999999999')
        ->and($result->orderId)->toBe('ORDER-4112')
        ->and($result->amount->minor)->toBe(85050)
        ->and($result->amount->currency)->toBe('BRL');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.mercadopago.com/v1/payments/999999999'
        && $request->method() === 'GET');
});

it('verifies the signature, then fetches the payment the notification points at', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/payment-approved.json'), 200),
    ]);

    $payload = mercadopagoFixture('webhook-payment.json');

    $event = Tahseel::gateway('mercadopago')->verifyAndParseWebhook(
        $payload,
        [],
        mercadopagoSignatureHeaders('999999999'),
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('999999999')
        ->and($event->reference)->toBe('ORDER-4112')
        ->and($event->amount->minor)->toBe(85050)
        ->and($event->createdAt)->toBe('2026-12-03T21:13:02.000-03:00');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.mercadopago.com/v1/payments/999999999');
});

it('reads the data.id from the query string when the body lacks it', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/payment-approved.json'), 200),
    ]);

    $event = Tahseel::gateway('mercadopago')->verifyAndParseWebhook(
        ['type' => 'payment'],
        ['data.id' => '999999999'],
        mercadopagoSignatureHeaders('999999999'),
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded);
});

it('rejects a tampered, stale or missing signature', function () {
    $gateway = Tahseel::gateway('mercadopago');
    $payload = mercadopagoFixture('webhook-payment.json');

    // right shape, wrong secret
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], mercadopagoSignatureHeaders('999999999', null, 'req_test_123', 'wrong_secret')))
        ->toThrow(InvalidSignatureException::class);

    // signed 20 minutes ago: outside the documented 300-second tolerance
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], mercadopagoSignatureHeaders('999999999', (int) (microtime(true) * 1000) - 1200000)))
        ->toThrow(InvalidSignatureException::class);

    // no x-signature at all
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], []))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the webhook secret', function () {
    config()->set('tahseel.drivers.mercadopago.webhook_secret', null);

    expect(fn () => Tahseel::gateway('mercadopago')->verifyAndParseWebhook(mercadopagoFixture('webhook-payment.json'), [], mercadopagoSignatureHeaders('999999999')))
        ->toThrow(ConfigurationException::class);
});

it('refuses a non-payment notification, even correctly signed', function () {
    $payload = ['type' => 'subscription', 'data' => ['id' => '999999999']];

    expect(fn () => Tahseel::gateway('mercadopago')->verifyAndParseWebhook($payload, [], mercadopagoSignatureHeaders('999999999')))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds in major units with the documented idempotency key', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/refund-approved.json'), 201),
    ]);

    $result = Tahseel::gateway('mercadopago')->refund(new RefundRequest(
        transactionId: '999999999',
        orderId: 'ORDER-4112',
        amount: Money::of('850.50', 'BRL'),
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('1009042015');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.mercadopago.com/v1/payments/999999999/refunds'
        && $request['amount'] === 850.5
        && $request->hasHeader('X-Idempotency-Key', 'tahseel-refund-999999999-85050'));
});

it('sends an empty body for a full refund', function () {
    Http::fake([
        'api.mercadopago.com/*' => Http::response($this->fixture('mercadopago/refund-approved.json'), 201),
    ]);

    Tahseel::gateway('mercadopago')->refund(new RefundRequest(transactionId: '999999999'));

    Http::assertSent(fn (Request $request): bool => $request->data() === []);
});

it('needs the payment id for a refund', function () {
    expect(fn () => Tahseel::gateway('mercadopago')->refund(new RefundRequest(orderId: 'ORDER-4112', amount: Money::of('850.50', 'BRL'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
