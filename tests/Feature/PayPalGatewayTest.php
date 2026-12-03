<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tahseel\Data\CaptureRequest;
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
use Tahseel\Gateways\PayPal\PayPalGateway;

function paypalRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'USD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

function paypalFakeApi(): void
{
    Http::fake([
        'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
            'access_token' => 'A21AA-test-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 32400,
        ], 200),
    ]);
}

function paypalHeaders(): array
{
    return [
        'PAYPAL-TRANSMISSION-ID' => 'd5f4e2a0-1234-5678-9abc-def012345678',
        'PAYPAL-TRANSMISSION-TIME' => '2026-12-03T19:05:23Z',
        'PAYPAL-TRANSMISSION-SIG' => 'dGVzdC1zaWduYXR1cmU=',
        'PAYPAL-CERT-URL' => 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-test',
        'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
    ];
}

it('resolves the paypal driver by name', function () {
    expect(Tahseel::gateway('paypal'))->toBeInstanceOf(PayPalGateway::class)
        ->and(Tahseel::gateway('paypal')->name())->toBe('paypal');
});

it('creates an order and returns the approve url', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response($this->fixture('paypal/order-created.json'), 201),
    ]);

    $session = Tahseel::gateway('paypal')->createPayment(paypalRequest());

    expect($session->gateway)->toBe('paypal')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('7XS12345AB678901C')
        ->and($session->checkoutUrl)->toBe('https://www.sandbox.paypal.com/checkoutnow?token=7XS12345AB678901C');

    Http::assertSent(function (Request $request) {
        if ($request->url() !== 'https://api-m.sandbox.paypal.com/v2/checkout/orders') {
            return false;
        }

        return $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer A21AA-test-access-token')
            && $request['intent'] === 'CAPTURE'
            && $request['purchase_units'][0]['reference_id'] === 'ORDER-1042'
            && $request['purchase_units'][0]['custom_id'] === 'ORDER-1042'
            && $request['purchase_units'][0]['amount']['currency_code'] === 'USD'
            && $request['purchase_units'][0]['amount']['value'] === '250.00'
            && $request['purchase_units'][0]['description'] === 'Pro plan'
            && $request['application_context']['return_url'] === 'https://example.test/checkout/done'
            && $request['application_context']['cancel_url'] === 'https://example.test/checkout/done';
    });
});

it('gets its OAuth token with Basic auth and the client credentials grant', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response($this->fixture('paypal/order-created.json'), 201),
    ]);

    Tahseel::gateway('paypal')->createPayment(paypalRequest());

    Http::assertSent(function (Request $request) {
        if ($request->url() !== 'https://api-m.sandbox.paypal.com/v1/oauth2/token') {
            return false;
        }

        $expected = 'Basic '.base64_encode('paypal-test-client-id:paypal-test-client-secret');

        return $request->method() === 'POST'
            && $request->hasHeader('Authorization', $expected)
            && $request['grant_type'] === 'client_credentials';
    });
});

it('sends decimal strings, so a fractional amount stays exact', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response($this->fixture('paypal/order-created.json'), 201),
    ]);

    Tahseel::gateway('paypal')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'USD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696'),
    ));

    Http::assertSent(function (Request $request) {
        return str_ends_with($request->url(), '/v2/checkout/orders')
            && $request['purchase_units'][0]['amount']['value'] === '19.99';
    });
});

it('reuses the token inside one gateway instance', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response($this->fixture('paypal/order-created.json'), 201),
    ]);

    $gateway = Tahseel::gateway('paypal');
    $gateway->createPayment(paypalRequest());
    $gateway->createPayment(paypalRequest());

    $tokens = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === 'https://api-m.sandbox.paypal.com/v1/oauth2/token');

    expect($tokens)->toHaveCount(1);
});

it('turns a rejection into a GatewayException', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response(['name' => 'INVALID_REQUEST', 'message' => 'Request is not well-formed.'], 422),
    ]);

    try {
        Tahseel::gateway('paypal')->createPayment(paypalRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->gateway)->toBe('paypal');
    }
});

it('demands a return url', function () {
    config()->set('tahseel.drivers.paypal.return_url', null);

    expect(fn () => Tahseel::gateway('paypal')->createPayment(paypalRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without credentials', function () {
    config()->set('tahseel.drivers.paypal.client_id', null);

    expect(fn () => Tahseel::gateway('paypal')->createPayment(paypalRequest()))
        ->toThrow(ConfigurationException::class);

    config()->set('tahseel.drivers.paypal.client_id', 'paypal-test-client-id');
    config()->set('tahseel.drivers.paypal.client_secret', null);

    expect(fn () => Tahseel::gateway('paypal')->createPayment(paypalRequest()))
        ->toThrow(ConfigurationException::class);
});

it('captures an approved order and reports the capture id', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/checkout/orders/7XS12345AB678901C/capture' => Http::response($this->fixture('paypal/order-captured.json'), 201),
    ]);

    $result = Tahseel::gateway('paypal')->capture(CaptureRequest::forTransaction('7XS12345AB678901C'));

    expect($result->operation)->toBe('capture')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('3C679366HH908993F')
        ->and($result->amount->minor)->toBe(25000)
        ->and($result->amount->currency)->toBe('USD');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api-m.sandbox.paypal.com/v2/checkout/orders/7XS12345AB678901C/capture'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer A21AA-test-access-token');
    });
});

it('refuses a partial capture, PayPal takes the full approved amount', function () {
    expect(fn () => Tahseel::gateway('paypal')->capture(CaptureRequest::forTransaction('7XS12345AB678901C', Money::of('100.00', 'USD'))))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('verifies a webhook through PayPal and normalises a completed capture', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-completed.json'), true);

    $event = Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders());

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('3C679366HH908993F')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('USD')
        ->and($event->createdAt)->toBe('2026-12-03T19:05:22Z');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature'
            && $request['webhook_id'] === 'wh_test_paypal_webhook_id'
            && $request['transmission_id'] === 'd5f4e2a0-1234-5678-9abc-def012345678'
            && $request['transmission_sig'] === 'dGVzdC1zaWduYXR1cmU='
            && $request['auth_algo'] === 'SHA256withRSA'
            && $request['webhook_event']['event_type'] === 'PAYMENT.CAPTURE.COMPLETED';
    });
});

it('rejects a webhook PayPal does not confirm', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'FAILURE'], 200),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-completed.json'), true);

    expect(fn () => Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders()))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a webhook with a missing transmission header', function () {
    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-completed.json'), true);

    $headers = paypalHeaders();
    unset($headers['PAYPAL-TRANSMISSION-SIG']);

    expect(fn () => Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], $headers))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the webhook id before verifying', function () {
    config()->set('tahseel.drivers.paypal.webhook_id', null);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-completed.json'), true);

    expect(fn () => Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders()))
        ->toThrow(ConfigurationException::class);
});

it('maps an approved order to pending, still waiting for capture', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-order-approved.json'), true);

    $event = Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders());

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->transactionId)->toBe('7XS12345AB678901C')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000);
});

it('maps a refunded capture', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-refunded.json'), true);

    $event = Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders());

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('3C679366HH908993F')
        ->and($event->amount->minor)->toBe(25000);
});

it('refuses an event type it does not handle, even when PayPal confirms it', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]);

    $payload = json_decode(file_get_contents(__DIR__.'/../Fixtures/paypal/webhook-capture-completed.json'), true);
    $payload['event_type'] = 'PAYMENT.DISPUTE.CREATED';

    expect(fn () => Tahseel::gateway('paypal')->verifyAndParseWebhook($payload, [], paypalHeaders()))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds a capture fully when no amount is given', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/payments/captures/3C679366HH908993F/refund' => Http::response($this->fixture('paypal/refund-completed.json'), 201),
    ]);

    $result = Tahseel::gateway('paypal')->refund(new RefundRequest(
        transactionId: '3C679366HH908993F',
        orderId: 'ORDER-1042',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('1JU08902781691411');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api-m.sandbox.paypal.com/v2/payments/captures/3C679366HH908993F/refund'
            && ! isset($request['amount'])
            && $request['custom_id'] === 'ORDER-1042';
    });
});

it('sends a decimal-string amount for a partial refund', function () {
    paypalFakeApi();
    Http::fake([
        'api-m.sandbox.paypal.com/v2/payments/captures/3C679366HH908993F/refund' => Http::response($this->fixture('paypal/refund-completed.json'), 201),
    ]);

    Tahseel::gateway('paypal')->refund(new RefundRequest(
        transactionId: '3C679366HH908993F',
        amount: Money::minor(1999, 'USD'),
    ));

    Http::assertSent(function (Request $request) {
        return str_ends_with($request->url(), '/refund')
            && $request['amount']['currency_code'] === 'USD'
            && $request['amount']['value'] === '19.99';
    });
});

it('needs the capture id for a refund', function () {
    expect(fn () => Tahseel::gateway('paypal')->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('250.00', 'USD'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
