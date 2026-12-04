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
use Tahseel\Gateways\Flutterwave\FlutterwaveGateway;

const FLUTTERWAVE_SECRET_HASH = 'test_flutterwave_secret_hash';

function flutterwaveRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: $overrides['amount'] ?? Money::of('100', 'NGN'),
        customer: $overrides['customer'] ?? new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '08012345678', email: 'ahmed@example.com'),
        description: 'Order ORDER-6112',
        redirectionUrl: $overrides['redirectionUrl'] ?? null,
        expirationSeconds: $overrides['expirationSeconds'] ?? null,
    );
}

/**
 * @return array<string, string>
 */
function flutterwaveHeaders(string $hash = FLUTTERWAVE_SECRET_HASH): array
{
    return ['verif-hash' => $hash];
}

/**
 * The documented charge notification: event + data. A failed payment
 * arrives the same way, so the status lives in data.status.
 *
 * @return array<string, mixed>
 */
function flutterwaveChargeWebhook(int $id = 288200108, string $status = 'successful', string $reference = 'ORDER-6112'): array
{
    return [
        'event' => 'charge.completed',
        'data' => [
            'id' => $id,
            'tx_ref' => $reference,
            'flw_ref' => 'PeterEkene/FLW270177170',
            'amount' => 100,
            'currency' => 'NGN',
            'charged_amount' => 100,
            'status' => $status,
            'payment_type' => 'card',
            'created_at' => '2020-07-06T19:17:04.000Z',
            'customer' => ['id' => 215604089, 'name' => 'Yemi Desola', 'email' => 'user@gmail.com'],
        ],
    ];
}

it('resolves the flutterwave driver by name', function () {
    expect(Tahseel::gateway('flutterwave'))->toBeInstanceOf(FlutterwaveGateway::class)
        ->and(Tahseel::gateway('flutterwave')->name())->toBe('flutterwave');
});

it('creates a payment and returns the hosted checkout url', function () {
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    $session = Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest());

    expect($session->gateway)->toBe('flutterwave')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->checkoutUrl)->toBe('https://checkout.flutterwave.com/v3/hosted/pay/flwlnk-01hynrt7cd1fpm6gtef6khn93g');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.flutterwave.com/v3/payments'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer FLWSECK_TEST-test_secret_key')
            && $request['tx_ref'] === 'ORDER-6112'
            && $request['amount'] === 100
            && $request['currency'] === 'NGN'
            && $request['redirect_url'] === 'https://example.test/checkout/done'
            && $request['customer']['email'] === 'ahmed@example.com'
            && $request['customer']['name'] === 'Ahmed Elbanby'
            && $request['customer']['phonenumber'] === '08012345678';
    });
});

it('sends major units, the documented convention', function () {
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest([
        'amount' => Money::of('7500', 'NGN'),
    ]));

    // 7,500 naira goes on the wire as 7500, not 750000.
    Http::assertSent(fn (Request $request): bool => $request['amount'] === 7500);
});

it('keeps the minor units in a decimal string', function () {
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest([
        'amount' => Money::of('199.99', 'NGN'),
    ]));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '199.99');
});

it('maps an expiry to the documented session window', function () {
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest(['expirationSeconds' => 1800]));

    Http::assertSent(fn (Request $request): bool => $request['session_duration'] === 30);
});

it('passes the configured payment options and title', function () {
    config()->set('tahseel.drivers.flutterwave.payment_options', 'card, ussd, mobilemoneyghana');
    config()->set('tahseel.drivers.flutterwave.title', 'Elbanby Store');

    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest());

    Http::assertSent(fn (Request $request): bool => $request['payment_options'] === 'card, ussd, mobilemoneyghana'
        && $request['customizations']['title'] === 'Elbanby Store');
});

it('uses the request redirect url over the configured one', function () {
    Http::fake([
        'api.flutterwave.com/v3/payments' => Http::response($this->fixture('flutterwave/payment-created.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest([
        'redirectionUrl' => 'https://example.test/orders/6112',
    ]));

    Http::assertSent(fn (Request $request): bool => $request['redirect_url'] === 'https://example.test/orders/6112');
});

it('demands a customer email', function () {
    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest([
        'customer' => new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '08012345678'),
    ]));
})->throws(InvalidPaymentRequestException::class);

it('demands a redirect url', function () {
    config()->set('tahseel.drivers.flutterwave.redirect_url', null);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest());
})->throws(InvalidPaymentRequestException::class);

it('demands a secret key', function () {
    config()->set('tahseel.drivers.flutterwave.secret_key', null);

    Tahseel::gateway('flutterwave')->createPayment(flutterwaveRequest());
})->throws(ConfigurationException::class);

it('treats the documented HTTP 200 error envelope as a failure', function () {
    Http::fake([
        'api.flutterwave.com/*' => Http::response($this->fixture('flutterwave/webhook-error-envelope.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->fetchPaymentStatus('999');
})->throws(GatewayException::class);

it('verifies a charge through the api, not through the webhook body', function () {
    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/verify' => Http::response($this->fixture('flutterwave/transaction-verified.json'), 200),
    ]);

    $event = Tahseel::gateway('flutterwave')->verifyAndParseWebhook(
        flutterwaveChargeWebhook(),
        [],
        flutterwaveHeaders(),
    );

    expect($event->gateway)->toBe('flutterwave')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->pending)->toBeFalse()
        ->and($event->transactionId)->toBe('288200108')
        ->and($event->reference)->toBe('ORDER-6112')
        ->and($event->amount->toMinor())->toBe(10000)
        ->and($event->amount->currency)->toBe('NGN');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.flutterwave.com/v3/transactions/288200108/verify'
        && $request->hasHeader('Authorization', 'Bearer FLWSECK_TEST-test_secret_key'));
});

it('believes the api when the webhook body claims a success the api denies', function () {
    Http::fake([
        'api.flutterwave.com/v3/transactions/408136545/verify' => Http::response($this->fixture('flutterwave/transaction-failed.json'), 200),
    ]);

    $event = Tahseel::gateway('flutterwave')->verifyAndParseWebhook(
        flutterwaveChargeWebhook(408136545, 'successful', 'ORDER-6113'),
        [],
        flutterwaveHeaders(),
    );

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->success)->toBeFalse();
});

it('rejects a webhook with the wrong secret hash and never calls the api', function () {
    Http::fake();

    expect(fn () => Tahseel::gateway('flutterwave')->verifyAndParseWebhook(
        flutterwaveChargeWebhook(),
        [],
        flutterwaveHeaders('not-the-secret'),
    ))->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('rejects a webhook with no secret hash', function () {
    Http::fake();

    expect(fn () => Tahseel::gateway('flutterwave')->verifyAndParseWebhook(flutterwaveChargeWebhook()))
        ->toThrow(InvalidSignatureException::class);

    Http::assertNothingSent();
});

it('demands a secret hash for webhooks', function () {
    config()->set('tahseel.drivers.flutterwave.secret_hash', null);

    Tahseel::gateway('flutterwave')->verifyAndParseWebhook(flutterwaveChargeWebhook(), [], flutterwaveHeaders());
})->throws(ConfigurationException::class);

it('refuses an event it does not understand', function () {
    Http::fake();

    Tahseel::gateway('flutterwave')->verifyAndParseWebhook(
        ['event' => 'transfer.completed', 'data' => ['id' => 1, 'status' => 'SUCCESSFUL']],
        [],
        flutterwaveHeaders(),
    );
})->throws(InvalidWebhookException::class);

it('refuses a charge notification without a transaction id', function () {
    Http::fake();

    Tahseel::gateway('flutterwave')->verifyAndParseWebhook(
        ['event' => 'charge.completed', 'data' => ['status' => 'successful']],
        [],
        flutterwaveHeaders(),
    );
})->throws(GatewayException::class);

it('settles a refund notification through the refund read', function () {
    Http::fake([
        'api.flutterwave.com/v3/refunds/89074' => Http::response($this->fixture('flutterwave/refund-fetched.json'), 200),
    ]);

    // The documented refund notification: a flat PascalCase object with no
    // event field.
    $event = Tahseel::gateway('flutterwave')->verifyAndParseWebhook([
        'id' => 89074,
        'AmountRefunded' => 5000,
        'status' => 'completed',
        'FlwRef' => 'flwm3s4m0c1754324273641',
        'destination' => 'payment_source',
        'TransactionId' => 8784082,
        'createdAt' => '2025-08-04T16:18:31.000Z',
    ], [], flutterwaveHeaders());

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('8784082')
        ->and($event->amount->toMinor())->toBe(500000)
        ->and($event->amount->currency)->toBe('NGN');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.flutterwave.com/v3/refunds/89074');
});

it('refunds the whole payment when no amount is given', function () {
    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/refund' => Http::response($this->fixture('flutterwave/refund-initiated.json'), 200),
    ]);

    $result = Tahseel::gateway('flutterwave')->refund(new RefundRequest(
        transactionId: '288200108',
        orderId: 'ORDER-6112',
    ));

    // "completed" means initiated and pending disbursement, not money back.
    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('8612')
        ->and($result->amount?->toMinor())->toBe(500000);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.flutterwave.com/v3/transactions/288200108/refund'
        && ! array_key_exists('amount', $request->data()));
});

it('sends a partial refund in major units', function () {
    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/refund' => Http::response($this->fixture('flutterwave/refund-initiated.json'), 200),
    ]);

    Tahseel::gateway('flutterwave')->refund(new RefundRequest(
        transactionId: '288200108',
        amount: Money::of('1500', 'NGN'),
        reason: 'Product out of stock',
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === 1500
        && $request['comments'] === 'Product out of stock');
});

it('reports a completed-* refund as refunded', function () {
    $fixture = $this->fixture('flutterwave/refund-initiated.json');
    $fixture['data']['status'] = 'completed-mpgs';

    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/refund' => Http::response($fixture, 200),
    ]);

    $result = Tahseel::gateway('flutterwave')->refund(new RefundRequest(transactionId: '288200108'));

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->pending())->toBeFalse();
});

it('reports a failed refund as failed', function () {
    $fixture = $this->fixture('flutterwave/refund-initiated.json');
    $fixture['data']['status'] = 'failed';

    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/refund' => Http::response($fixture, 200),
    ]);

    $result = Tahseel::gateway('flutterwave')->refund(new RefundRequest(transactionId: '288200108'));

    expect($result->status)->toBe(PaymentStatus::Failed);
});

it('demands a transaction id for a refund', function () {
    Tahseel::gateway('flutterwave')->refund(new RefundRequest(orderId: 'ORDER-6112'));
})->throws(InvalidPaymentRequestException::class);

it('fetches a transaction status for the post-redirect check', function () {
    Http::fake([
        'api.flutterwave.com/v3/transactions/288200108/verify' => Http::response($this->fixture('flutterwave/transaction-verified.json'), 200),
    ]);

    $result = Tahseel::gateway('flutterwave')->fetchPaymentStatus('288200108');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('288200108')
        ->and($result->orderId)->toBe('ORDER-6112')
        ->and($result->amount->currency)->toBe('NGN');
});
