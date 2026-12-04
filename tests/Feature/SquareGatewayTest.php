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
use Tahseel\Gateways\Square\SquareGateway;

const SQUARE_NOTIFICATION_URL = 'https://example.test/tahseel/webhooks/square';

function squareRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::of('95', 'USD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '01000000000', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
    );
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function squareSigned(array $payload): array
{
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);

    return [
        $payload + ['_raw' => $raw],
        ['x-square-hmacsha256-signature' => squareSign($raw)],
    ];
}

function squareSign(string $raw, string $url = SQUARE_NOTIFICATION_URL): string
{
    return base64_encode(hash_hmac('sha256', $url.$raw, 'asdf1234', true));
}

/**
 * @return array<string, mixed>
 */
function squarePaymentEvent(string $status = 'COMPLETED'): array
{
    return [
        'merchant_id' => '6SSW7HV8K2ST5',
        'type' => 'payment.updated',
        'event_id' => '13b867cf-db3d-4b1c-90b6-2f32a9d78124',
        'created_at' => '2026-12-04T02:34:35.087Z',
        'data' => [
            'type' => 'payment',
            'id' => 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY',
            'object' => [
                'payment' => [
                    'id' => 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY',
                    'status' => $status,
                    'amount_money' => ['amount' => 9500, 'currency' => 'USD'],
                ],
            ],
        ],
    ];
}

it('resolves the square driver by name', function () {
    expect(Tahseel::gateway('square'))->toBeInstanceOf(SquareGateway::class)
        ->and(Tahseel::gateway('square')->name())->toBe('square');
});

it('creates a payment link and returns the hosted url', function () {
    Http::fake([
        'connect.squareup.com/v2/online-checkout/payment-links' => Http::response($this->fixture('square/payment-link.json'), 200),
    ]);

    $session = Tahseel::gateway('square')->createPayment(squareRequest());

    expect($session->gateway)->toBe('square')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->intentionId)->toBe('PKVT6XGJZXYUP3NZ')
        ->and($session->orderId)->toBe('o4b7saqp4HzhNttf5AJxC0Srjd4F')
        ->and($session->checkoutUrl)->toBe('https://square.link/u/EXAMPLE');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://connect.squareup.com/v2/online-checkout/payment-links'
        && $request->hasHeader('Authorization', 'Bearer sandbox-access-token')
        && $request->hasHeader('Square-Version', '2026-11-18')
        && $request['quick_pay']['name'] === 'Order ORDER-6112'
        && $request['quick_pay']['price_money']['amount'] === 9500
        && $request['quick_pay']['price_money']['currency'] === 'USD'
        && $request['quick_pay']['location_id'] === 'L88917AVBK2S5'
        && $request['note'] === 'ORDER-6112'
        && $request['checkout_options']['redirect_url'] === 'https://example.test/checkout/done'
        && is_string($request['idempotency_key']));
});

it('demands the location the link belongs to', function () {
    config()->set('tahseel.drivers.square.location_id', null);

    Tahseel::gateway('square')->createPayment(squareRequest());
})->throws(ConfigurationException::class);

it('verifies a signed notification and believes the api read', function () {
    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response($this->fixture('square/payment-completed.json'), 200),
    ]);

    [$payload, $headers] = squareSigned(squarePaymentEvent('COMPLETED'));

    $event = Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->gateway)->toBe('square')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount?->toMinor())->toBe(9500);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://connect.squareup.com/v2/payments/bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY');
});

it('rejects a notification with the wrong signature and never calls the api', function () {
    Http::fake();

    [$payload] = squareSigned(squarePaymentEvent());

    expect(fn () => Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], ['x-square-hmacsha256-signature' => 'bm90LXRoZS1yaWdodC1zaWduYXR1cmU=']))
        ->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('rejects a notification with no signature header', function () {
    Http::fake();

    [$payload] = squareSigned(squarePaymentEvent());

    expect(fn () => Tahseel::gateway('square')->verifyAndParseWebhook($payload))
        ->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('refuses to verify a body it cannot see the raw bytes of', function () {
    Http::fake();

    $payload = squarePaymentEvent();

    expect(fn () => Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], ['x-square-hmacsha256-signature' => 'anything']))
        ->toThrow(InvalidWebhookException::class);

    Http::assertNothingSent();
});

it('matches the signature example published in the square docs', function () {
    // Square's own verification example: notification URL
    // https://example.com/webhook, signature key asdf1234, body
    // {"hello":"world"}, header value below. A match here proves the
    // documented recipe (url + raw body, base64) is what this driver uses.
    config()->set('tahseel.drivers.square.notification_url', 'https://example.com/webhook');
    Http::fake();

    $raw = '{"hello":"world"}';
    $signature = base64_encode(hash_hmac('sha256', 'https://example.com/webhook'.$raw, 'asdf1234', true));

    expect($signature)->toBe('2kRE5qRU2tR+tBGlDwMEw2avJ7QM4ikPYD/PJ3bd9Og=');

    // The signature passes and the event itself is refused as unknown.
    expect(fn () => Tahseel::gateway('square')->verifyAndParseWebhook(['_raw' => $raw], [], ['x-square-hmacsha256-signature' => $signature]))
        ->toThrow(InvalidWebhookException::class);
});

it('reports an authorised but uncaptured payment as pending', function () {
    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response($this->fixture('square/payment-approved.json'), 200),
    ]);

    [$payload, $headers] = squareSigned(squarePaymentEvent('COMPLETED'));

    $event = Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->status)->toBe(PaymentStatus::Pending)
        ->and($event->pending)->toBeTrue()
        ->and($event->success)->toBeFalse();
});

it('maps a canceled payment to failed', function () {
    $fixture = $this->fixture('square/payment-completed.json');
    $fixture['payment']['status'] = 'CANCELED';

    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response($fixture, 200),
    ]);

    [$payload, $headers] = squareSigned(squarePaymentEvent('CANCELED'));

    expect(Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers)->status)->toBe(PaymentStatus::Failed);
});

it('refuses a payment status outside the documented set', function () {
    $fixture = $this->fixture('square/payment-completed.json');
    $fixture['payment']['status'] = 'SETTLED';

    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response($fixture, 200),
    ]);

    [$payload, $headers] = squareSigned(squarePaymentEvent());

    Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers);
})->throws(InvalidWebhookException::class);

it('refuses an event type it does not understand', function () {
    Http::fake();

    [$payload, $headers] = squareSigned([
        'merchant_id' => '6SSW7HV8K2ST5',
        'type' => 'inventory.count.updated',
        'event_id' => 'evt-1',
        'data' => ['type' => 'inventory_count', 'id' => 'x', 'object' => []],
    ]);

    expect(fn () => Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers))
        ->toThrow(InvalidWebhookException::class);

    Http::assertNothingSent();
});

it('reports an approved refund notification as refunded', function () {
    Http::fake();

    [$payload, $headers] = squareSigned([
        'merchant_id' => '6SSW7HV8K2ST5',
        'type' => 'refund.updated',
        'event_id' => 'evt-2',
        'data' => [
            'type' => 'refund',
            'id' => 'r-1',
            'object' => ['refund' => $this->fixture('square/refund-approved.json')['refund']],
        ],
    ]);

    $event = Tahseel::gateway('square')->verifyAndParseWebhook($payload, [], $headers);

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY')
        ->and($event->amount?->toMinor())->toBe(9500);
});

it('refunds a payment in minor units with a short idempotency key', function () {
    Http::fake([
        'connect.squareup.com/v2/refunds' => Http::response($this->fixture('square/refund-pending.json'), 200),
    ]);

    $result = Tahseel::gateway('square')->refund(new RefundRequest(
        transactionId: 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY',
        amount: Money::of('95', 'USD'),
        reason: 'Returned the shoes',
    ));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY_KlWP8IC1557ddwc9QWTKrCVU6m0JXDz15R2Qym5eQfR')
        ->and($result->orderId)->toBe('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://connect.squareup.com/v2/refunds'
        && $request['payment_id'] === 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY'
        && $request['amount_money']['amount'] === 9500
        && $request['amount_money']['currency'] === 'USD'
        && $request['reason'] === 'Returned the shoes'
        && strlen((string) $request['idempotency_key']) <= 45);
});

it('demands an explicit amount for a refund', function () {
    Tahseel::gateway('square')->refund(new RefundRequest(transactionId: 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY'));
})->throws(InvalidPaymentRequestException::class);

it('demands the square payment id for a refund', function () {
    Tahseel::gateway('square')->refund(new RefundRequest(orderId: ' ', amount: Money::of('1', 'USD')));
})->throws(InvalidPaymentRequestException::class);

it('reads a payment status from the api', function () {
    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response($this->fixture('square/payment-completed.json'), 200),
    ]);

    $result = Tahseel::gateway('square')->fetchPaymentStatus('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY');

    expect($result->operation)->toBe('status')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY')
        ->and($result->orderId)->toBe('o4b7saqp4HzhNttf5AJxC0Srjd4F')
        ->and($result->amount?->toMinor())->toBe(9500);
});

it('surfaces a square error instead of inventing a status', function () {
    Http::fake([
        'connect.squareup.com/v2/payments/*' => Http::response([
            'errors' => [['code' => 'NOT_FOUND', 'detail' => 'Payment not found', 'category' => 'INVALID_REQUEST_ERROR']],
        ], 404),
    ]);

    Tahseel::gateway('square')->fetchPaymentStatus('does-not-exist');
})->throws(GatewayException::class);
