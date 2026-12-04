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
use Tahseel\Gateways\Klarna\KlarnaGateway;

const KLARNA_CALLBACK_TOKEN = 'one-time-callback-token';

function klarnaRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::of('95', 'SEK'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '07000212345', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        notificationUrl: $overrides['notificationUrl'] ?? null,
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
    );
}

/**
 * @return array<string, string>
 */
function klarnaQuery(string $token = KLARNA_CALLBACK_TOKEN): array
{
    return ['secret' => $token];
}

/**
 * The documented status callback: an event id and the session object.
 *
 * @return array<string, mixed>
 */
function klarnaCallback(string $status = 'COMPLETED'): array
{
    return [
        'event_id' => 'evt_01HXYZ',
        'session' => [
            'session_id' => '9cbc9884-1fdb-45a8-9694-9340340d0436',
            'status' => $status,
            'updated_at' => '2026-12-04T06:12:44.000Z',
            'expires_at' => '2026-12-04T09:22:05.563Z',
        ],
    ];
}

it('resolves the klarna driver by name', function () {
    expect(Tahseel::gateway('klarna'))->toBeInstanceOf(KlarnaGateway::class)
        ->and(Tahseel::gateway('klarna')->name())->toBe('klarna');
});

it('creates a payment session and a hosted page in one call', function () {
    Http::fake([
        'api.playground.klarna.com/payments/v1/sessions' => Http::response($this->fixture('klarna/payment-session.json'), 200),
        'api.playground.klarna.com/hpp/v1/sessions' => Http::response($this->fixture('klarna/hpp-session.json'), 201),
    ]);

    $session = Tahseel::gateway('klarna')->createPayment(klarnaRequest());

    expect($session->gateway)->toBe('klarna')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->intentionId)->toBe('9cbc9884-1fdb-45a8-9694-9340340d0436')
        ->and($session->checkoutUrl)->toBe('https://pay.klarna.com/eu/hpp/payments/2OCkffK')
        ->and($session->clientSecret)->toBe('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpZCI6IjAwMDAwMDAwMDAtMDAwMDAtMDAwMC0wMDAwMDAwMC0wMDAwIn0.signature')
        ->and($session->expiresAt)->toBe('2026-12-04T09:22:05.563Z');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.playground.klarna.com/payments/v1/sessions'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('merchant-username:merchant-password'))
        && $request['order_amount'] === 9500
        && $request['purchase_currency'] === 'SEK'
        && $request['purchase_country'] === 'SE'
        && $request['intent'] === 'buy'
        && $request['merchant_reference1'] === 'ORDER-6112'
        && $request['order_lines'][0]['unit_price'] === 9500
        && $request['order_lines'][0]['total_amount'] === 9500);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.playground.klarna.com/hpp/v1/sessions'
        && $request['payment_session_url'] === 'https://api.playground.klarna.com/payments/v1/sessions/068df369-13a7-4d47-a564-62f8408bb760'
        && str_contains($request['merchant_urls']['success'], 'authorization_token={{authorization_token}}')
        && str_contains($request['merchant_urls']['success'], 'session={{session_id}}')
        && str_contains($request['merchant_urls']['status_update'], 'secret='.KLARNA_CALLBACK_TOKEN));
});

it('demands the callback token it needs to authenticate callbacks', function () {
    config()->set('tahseel.drivers.klarna.callback_token', null);

    Tahseel::gateway('klarna')->createPayment(klarnaRequest());
})->throws(ConfigurationException::class);

it('verifies a status callback through the documented one-time token and the api', function () {
    Http::fake([
        'api.playground.klarna.com/hpp/v1/sessions/*' => Http::response($this->fixture('klarna/hpp-completed.json'), 200),
    ]);

    $event = Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback(), klarnaQuery());

    expect($event->gateway)->toBe('klarna')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('9cbc9884-1fdb-45a8-9694-9340340d0436')
        ->and($event->createdAt)->toBe('2026-12-04T06:12:44.000Z');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.playground.klarna.com/hpp/v1/sessions/9cbc9884-1fdb-45a8-9694-9340340d0436');
});

it('rejects a callback with the wrong one-time token and never calls the api', function () {
    Http::fake();

    expect(fn () => Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback(), klarnaQuery('guessed-token')))
        ->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('rejects a callback with no token at all', function () {
    Http::fake();

    expect(fn () => Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback()))
        ->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('believes the api when the callback claims a status the session does not have', function () {
    Http::fake([
        'api.playground.klarna.com/hpp/v1/sessions/*' => Http::response($this->fixture('klarna/hpp-in-progress.json'), 200),
    ]);

    $event = Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback('COMPLETED'), klarnaQuery());

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse();
});

it('maps a failed session to failed', function () {
    Http::fake([
        'api.playground.klarna.com/hpp/v1/sessions/*' => Http::response($this->fixture('klarna/hpp-failed.json'), 200),
    ]);

    $event = Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback('FAILED'), klarnaQuery());

    expect($event->status)->toBe(PaymentStatus::Failed);
});

it('refuses a session status outside the documented set', function () {
    $fixture = $this->fixture('klarna/hpp-in-progress.json');
    $fixture['status'] = 'SOMETHING_NEW';

    Http::fake([
        'api.playground.klarna.com/hpp/v1/sessions/*' => Http::response($fixture, 200),
    ]);

    Tahseel::gateway('klarna')->verifyAndParseWebhook(klarnaCallback(), klarnaQuery());
})->throws(InvalidWebhookException::class);

it('refuses a callback without a session id', function () {
    Http::fake();

    Tahseel::gateway('klarna')->verifyAndParseWebhook(['event_id' => 'evt_1', 'session' => ['status' => 'COMPLETED']], klarnaQuery());
})->throws(GatewayException::class);

it('places the order that actually charges the customer', function () {
    Http::fake([
        'api.playground.klarna.com/payments/v1/authorizations/*/order' => Http::response($this->fixture('klarna/order-placed.json'), 200),
    ]);

    $result = Tahseel::gateway('klarna')->placeOrder('b4bd3423-24e3-4c0f-9c3e-4d2f8a1b6c7d', klarnaRequest());

    expect($result->operation)->toBe('place_order')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('3eaeb557-5e30-47f8-b840-b8d987f5945d')
        ->and($result->orderId)->toBe('ORDER-6112')
        ->and($result->amount?->toMinor())->toBe(9500);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.playground.klarna.com/payments/v1/authorizations/b4bd3423-24e3-4c0f-9c3e-4d2f8a1b6c7d/order'
        && $request['order_amount'] === 9500
        && $request['purchase_currency'] === 'SEK'
        && $request['merchant_urls']['confirmation'] === 'https://example.test/checkout/done');
});

it('reports a rejected fraud assessment as failed', function () {
    $fixture = $this->fixture('klarna/order-placed.json');
    $fixture['fraud_status'] = 'REJECTED';

    Http::fake([
        'api.playground.klarna.com/payments/v1/authorizations/*/order' => Http::response($fixture, 200),
    ]);

    $result = Tahseel::gateway('klarna')->placeOrder('token-123', klarnaRequest());

    expect($result->status)->toBe(PaymentStatus::Failed);
});

it('demands an authorization token to place an order', function () {
    Tahseel::gateway('klarna')->placeOrder('  ', klarnaRequest());
})->throws(InvalidPaymentRequestException::class);

it('refunds a captured order in minor units with the documented idempotency key', function () {
    Http::fake([
        'api.playground.klarna.com/ordermanagement/v1/orders/*/refunds' => Http::response($this->fixture('klarna/refund-created.json'), 201),
    ]);

    $result = Tahseel::gateway('klarna')->refund(new RefundRequest(
        orderId: '3eaeb557-5e30-47f8-b840-b8d987f5945d',
        amount: Money::of('95', 'SEK'),
        reason: 'Returned the shoes',
    ));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('8a5b7d2e-0f6c-4a1b-9d3e-2c7f5b8a1d40')
        ->and($result->orderId)->toBe('3eaeb557-5e30-47f8-b840-b8d987f5945d');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.playground.klarna.com/ordermanagement/v1/orders/3eaeb557-5e30-47f8-b840-b8d987f5945d/refunds'
        && $request->hasHeader('Klarna-Idempotency-Key')
        && $request['refunded_amount'] === 9500
        && $request['description'] === 'Returned the shoes');
});

it('demands an explicit amount for a refund', function () {
    Tahseel::gateway('klarna')->refund(new RefundRequest(orderId: '3eaeb557-5e30-47f8-b840-b8d987f5945d'));
})->throws(InvalidPaymentRequestException::class);

it('demands the klarna order id for a refund', function () {
    Tahseel::gateway('klarna')->refund(new RefundRequest(transactionId: ' ', amount: Money::of('1', 'SEK')));
})->throws(InvalidPaymentRequestException::class);
