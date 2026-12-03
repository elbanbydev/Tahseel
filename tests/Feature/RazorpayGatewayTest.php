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
use Tahseel\Gateways\Razorpay\RazorpayGateway;

function razorpayRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-3071',
        amount: Money::of('500.00', 'INR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+919876543210', email: 'ahmed@example.com'),
        description: 'Order ORDER-3071',
        extras: $overrides['extras'] ?? [],
    );
}

function razorpayPayload(string $fixture): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/razorpay/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $payload['_raw'] = $raw;

    return $payload;
}

/**
 * The documented webhook recipe: X-Razorpay-Signature is HMAC-SHA-256 of
 * the raw body keyed by the webhook secret.
 */
function razorpaySignature(string $raw, string $secret = 'test_razorpay_webhook_secret'): string
{
    return hash_hmac('sha256', $raw, $secret);
}

it('resolves the razorpay driver by name', function () {
    expect(Tahseel::gateway('razorpay'))->toBeInstanceOf(RazorpayGateway::class)
        ->and(Tahseel::gateway('razorpay')->name())->toBe('razorpay');
});

it('creates a payment link and returns the hosted short url', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response($this->fixture('razorpay/payment-link-created.json'), 200),
    ]);

    $session = Tahseel::gateway('razorpay')->createPayment(razorpayRequest());

    expect($session->gateway)->toBe('razorpay')
        ->and($session->reference)->toBe('ORDER-3071')
        ->and($session->intentionId)->toBe('plink_ExjpAUN3gVHrPJ')
        ->and($session->checkoutUrl)->toBe('https://rzp.io/i/nxrHnLJ');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.razorpay.com/v1/payment_links'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_key_id:test_razorpay_key_secret'))
            && $request['amount'] === 50000
            && $request['currency'] === 'INR'
            && $request['reference_id'] === 'ORDER-3071'
            && $request['callback_url'] === 'https://example.test/checkout/done'
            && $request['callback_method'] === 'get'
            && $request['notify']['sms'] === false
            && $request['reminder_enable'] === false
            && $request['customer']['email'] === 'ahmed@example.com'
            && $request['notes']['reference'] === 'ORDER-3071';
    });
});

it('sends minor units, so a fractional amount stays exact', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response($this->fixture('razorpay/payment-link-created.json'), 200),
    ]);

    Tahseel::gateway('razorpay')->createPayment(new PaymentRequest(
        reference: 'ORDER-3072',
        amount: Money::minor(19995, 'INR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+919876543210'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === 19995);
});

it('honours the documented 40-character reference limit', function () {
    expect(fn () => Tahseel::gateway('razorpay')->createPayment(razorpayRequest(['reference' => str_repeat('R', 41)])))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('demands a callback url', function () {
    config()->set('tahseel.drivers.razorpay.callback_url', null);

    expect(fn () => Tahseel::gateway('razorpay')->createPayment(razorpayRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without credentials', function () {
    config()->set('tahseel.drivers.razorpay.key_id', null);

    expect(fn () => Tahseel::gateway('razorpay')->createPayment(razorpayRequest()))
        ->toThrow(ConfigurationException::class);
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'An existing reference id has been passed']], 400),
    ]);

    try {
        Tahseel::gateway('razorpay')->createPayment(razorpayRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(400)
            ->and($exception->gateway)->toBe('razorpay');
    }
});

it('fetches a payment server-side after the callback', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response($this->fixture('razorpay/payment-captured.json'), 200),
    ]);

    $result = Tahseel::gateway('razorpay')->fetchPaymentStatus('pay_29QQoUBi66xm2f');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('pay_29QQoUBi66xm2f')
        ->and($result->orderId)->toBe('ORDER-3071')
        ->and($result->amount->minor)->toBe(50000)
        ->and($result->amount->currency)->toBe('INR');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.razorpay.com/v1/payments/pay_29QQoUBi66xm2f'
        && $request->method() === 'GET');
});

it('verifies the documented browser-callback signature', function () {
    $params = [
        'razorpay_payment_id' => 'pay_29QQoUBi66xm2f',
        'razorpay_payment_link_id' => 'plink_ExjpAUN3gVHrPJ',
        'razorpay_payment_link_reference_id' => 'ORDER-3071',
        'razorpay_payment_link_status' => 'paid',
    ];
    $params['razorpay_signature'] = hash_hmac('sha256', implode('|', [
        $params['razorpay_payment_link_id'],
        $params['razorpay_payment_link_reference_id'],
        $params['razorpay_payment_link_status'],
        $params['razorpay_payment_id'],
    ]), 'test_razorpay_key_secret');

    expect(Tahseel::gateway('razorpay')->verifyCallbackSignature($params))->toBeTrue();

    $params['razorpay_payment_link_status'] = 'partially_paid';

    expect(Tahseel::gateway('razorpay')->verifyCallbackSignature($params))->toBeFalse();

    expect(Tahseel::gateway('razorpay')->verifyCallbackSignature([]))->toBeFalse();
});

it('verifies the webhook signature and normalises a captured payment', function () {
    $payload = razorpayPayload('webhook-payment-captured.json');

    $event = Tahseel::gateway('razorpay')->verifyAndParseWebhook(
        $payload,
        [],
        ['X-Razorpay-Signature' => razorpaySignature($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('pay_29QQoUBi66xm2f')
        ->and($event->reference)->toBe('ORDER-3071')
        ->and($event->amount->minor)->toBe(50000)
        ->and($event->amount->currency)->toBe('INR')
        ->and($event->createdAt)->toBe(date('c', 1764790102));
});

it('rejects a wrong, missing or raw-less webhook signature', function () {
    $gateway = Tahseel::gateway('razorpay');
    $payload = razorpayPayload('webhook-payment-captured.json');

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['X-Razorpay-Signature' => razorpaySignature($payload['_raw'], 'wrong_secret')]))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], []))
        ->toThrow(InvalidSignatureException::class);

    unset($payload['_raw']);

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['X-Razorpay-Signature' => 'whatever']))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the webhook secret', function () {
    config()->set('tahseel.drivers.razorpay.webhook_secret', null);

    $payload = razorpayPayload('webhook-payment-captured.json');

    expect(fn () => Tahseel::gateway('razorpay')->verifyAndParseWebhook($payload, [], ['X-Razorpay-Signature' => razorpaySignature($payload['_raw'])]))
        ->toThrow(ConfigurationException::class);
});

it('maps a processed refund to refunded', function () {
    $payload = razorpayPayload('webhook-refund-processed.json');

    $event = Tahseel::gateway('razorpay')->verifyAndParseWebhook(
        $payload,
        [],
        ['X-Razorpay-Signature' => razorpaySignature($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('rfnd_Fc8mUeDrEKf08Y')
        ->and($event->reference)->toBe('ORDER-3071')
        ->and($event->amount->minor)->toBe(50000);
});

it('refuses an event type it does not handle, even correctly signed', function () {
    $payload = razorpayPayload('webhook-payment-captured.json');
    $payload['event'] = 'payment.dispute.created';
    $raw = json_encode(['event' => 'payment.dispute.created', 'payload' => $payload['payload'], 'created_at' => 1764790102]);
    $payload['_raw'] = $raw;

    expect(fn () => Tahseel::gateway('razorpay')->verifyAndParseWebhook($payload, [], ['X-Razorpay-Signature' => razorpaySignature($raw)]))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds with the documented idempotency header and reports pending until processed', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response($this->fixture('razorpay/refund-pending.json'), 200),
    ]);

    $result = Tahseel::gateway('razorpay')->refund(new RefundRequest(
        transactionId: 'pay_29QQoUBi66xm2f',
        orderId: 'ORDER-3071',
        amount: Money::of('500.00', 'INR'),
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('rfnd_Fc8mUeDrEKf08Y');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.razorpay.com/v1/payments/pay_29QQoUBi66xm2f/refund'
        && $request['amount'] === 50000
        && $request->hasHeader('X-Refund-Idempotency', 'tahseel-refund-pay_29QQoUBi66xm2f-50000'));
});

it('sends no amount for a full refund', function () {
    Http::fake([
        'api.razorpay.com/*' => Http::response($this->fixture('razorpay/refund-pending.json'), 200),
    ]);

    Tahseel::gateway('razorpay')->refund(new RefundRequest(transactionId: 'pay_29QQoUBi66xm2f'));

    Http::assertSent(fn (Request $request): bool => $request->data() === []);
});

it('needs the payment id for a refund', function () {
    expect(fn () => Tahseel::gateway('razorpay')->refund(new RefundRequest(orderId: 'ORDER-3071', amount: Money::of('500.00', 'INR'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
