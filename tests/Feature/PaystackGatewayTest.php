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
use Tahseel\Gateways\Paystack\PaystackGateway;

function paystackRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('25000.00', 'NGN'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+2348123456789', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

function paystackPayload(string $fixture): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/paystack/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $payload['_raw'] = $raw;

    return $payload;
}

/**
 * The current documented recipe: t= and v1= entries, HMAC-SHA-512 of
 * "{t}.{raw}" keyed by the whsec_ signing secret, fresh timestamp so the
 * documented 300-second tolerance does not fire.
 */
function paystackSignatureHeader(string $raw, string $secret = 'whsec_test_paystack_signing_secret', ?int $timestamp = null): string
{
    $timestamp ??= time();

    return 't='.$timestamp.',v1=whk_testkey:'.hash_hmac('sha512', $timestamp.'.'.$raw, $secret);
}

it('resolves the paystack driver by name', function () {
    expect(Tahseel::gateway('paystack'))->toBeInstanceOf(PaystackGateway::class)
        ->and(Tahseel::gateway('paystack')->name())->toBe('paystack');
});

it('initializes a transaction and returns the hosted checkout url', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response($this->fixture('paystack/transaction-initialized.json'), 200),
    ]);

    $session = Tahseel::gateway('paystack')->createPayment(paystackRequest());

    expect($session->gateway)->toBe('paystack')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('ORDER-1042')
        ->and($session->checkoutUrl)->toBe('https://checkout.paystack.com/3ni8kdavz62431k');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sk_test_paystack_secret')
            && $request['amount'] === '2500000'
            && $request['currency'] === 'NGN'
            && $request['reference'] === 'ORDER-1042'
            && $request['email'] === 'ahmed@example.com'
            && $request['callback_url'] === 'https://example.test/checkout/done';
    });
});

it('sends subunits, so a fractional amount stays exact', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response($this->fixture('paystack/transaction-initialized.json'), 200),
    ]);

    Tahseel::gateway('paystack')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(199950, 'NGN'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+2348123456789', email: 'ahmed@example.com'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === '199950');
});

it('needs the customer email, the API requires it', function () {
    expect(fn () => Tahseel::gateway('paystack')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::of('25000.00', 'NGN'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+2348123456789'),
    )))->toThrow(InvalidPaymentRequestException::class);
});

it('demands a callback url', function () {
    config()->set('tahseel.drivers.paystack.callback_url', null);

    expect(fn () => Tahseel::gateway('paystack')->createPayment(paystackRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without a secret key', function () {
    config()->set('tahseel.drivers.paystack.secret_key', null);

    expect(fn () => Tahseel::gateway('paystack')->createPayment(paystackRequest()))
        ->toThrow(ConfigurationException::class);
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Invalid key'], 401),
    ]);

    try {
        Tahseel::gateway('paystack')->createPayment(paystackRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(401)
            ->and($exception->gateway)->toBe('paystack');
    }
});

it('turns a false status on a 2xx into a GatewayException', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Duplicate reference'], 200),
    ]);

    expect(fn () => Tahseel::gateway('paystack')->createPayment(paystackRequest()))
        ->toThrow(GatewayException::class);
});

it('verifies a transaction server-side after the callback', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response($this->fixture('paystack/transaction-verified.json'), 200),
    ]);

    $result = Tahseel::gateway('paystack')->verifyTransactionStatus('ORDER-1042');

    expect($result->operation)->toBe('verify')
        ->and($result->status)->toBe(PaymentStatus::Succeeded)
        ->and($result->transactionId)->toBe('4099260516')
        ->and($result->amount->minor)->toBe(2500000)
        ->and($result->amount->currency)->toBe('NGN');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.paystack.co/transaction/verify/ORDER-1042'
        && $request->method() === 'GET');
});

it('verifies the current webhook scheme and normalises a successful charge', function () {
    $payload = paystackPayload('webhook-charge-success.json');

    $event = Tahseel::gateway('paystack')->verifyAndParseWebhook(
        $payload,
        [],
        ['Paystack-Signature' => paystackSignatureHeader($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('4099260516')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(2500000)
        ->and($event->amount->currency)->toBe('NGN')
        ->and($event->createdAt)->toBe('2026-12-03T19:04:11.000Z');
});

it('accepts any matching v1 when secrets rotate', function () {
    $payload = paystackPayload('webhook-charge-success.json');
    $t = time();
    $stale = 'v1=whk_old:'.hash_hmac('sha512', $t.'.'.$payload['_raw'], 'whsec_old_secret');
    $fresh = 'v1=whk_new:'.hash_hmac('sha512', $t.'.'.$payload['_raw'], 'whsec_test_paystack_signing_secret');

    $event = Tahseel::gateway('paystack')->verifyAndParseWebhook(
        $payload,
        [],
        ['Paystack-Signature' => 't='.$t.','.$stale.','.$fresh],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded);
});

it('rejects a stale, wrongly keyed or malformed current-scheme signature', function () {
    $gateway = Tahseel::gateway('paystack');
    $payload = paystackPayload('webhook-charge-success.json');

    // signed 20 minutes ago: the documented 300-second window rejects it
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['Paystack-Signature' => paystackSignatureHeader($payload['_raw'], 'whsec_test_paystack_signing_secret', time() - 1200)]))
        ->toThrow(InvalidSignatureException::class);

    // right t, wrong secret
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['Paystack-Signature' => paystackSignatureHeader($payload['_raw'], 'whsec_wrong')]))
        ->toThrow(InvalidSignatureException::class);

    // no v1 at all
    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['Paystack-Signature' => 't='.time()]))
        ->toThrow(InvalidSignatureException::class);
});

it('falls back to the documented legacy scheme when only x-paystack-signature arrives', function () {
    $payload = paystackPayload('webhook-charge-success.json');
    $legacy = hash_hmac('sha512', $payload['_raw'], 'sk_test_paystack_secret');

    $event = Tahseel::gateway('paystack')->verifyAndParseWebhook($payload, [], ['x-paystack-signature' => $legacy]);

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->transactionId)->toBe('4099260516');

    expect(fn () => Tahseel::gateway('paystack')->verifyAndParseWebhook($payload, [], ['x-paystack-signature' => hash_hmac('sha512', $payload['_raw'], 'sk_wrong')]))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => Tahseel::gateway('paystack')->verifyAndParseWebhook($payload, [], []))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the signing secret for the current scheme', function () {
    config()->set('tahseel.drivers.paystack.webhook_secret', null);

    $payload = paystackPayload('webhook-charge-success.json');

    expect(fn () => Tahseel::gateway('paystack')->verifyAndParseWebhook($payload, [], ['Paystack-Signature' => paystackSignatureHeader($payload['_raw'])]))
        ->toThrow(ConfigurationException::class);
});

it('maps a processed refund to refunded', function () {
    $payload = paystackPayload('webhook-refund-processed.json');

    $event = Tahseel::gateway('paystack')->verifyAndParseWebhook(
        $payload,
        [],
        ['Paystack-Signature' => paystackSignatureHeader($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(2500000);
});

it('refuses an event type it does not handle, even correctly signed', function () {
    $payload = paystackPayload('webhook-charge-success.json');
    $payload['event'] = 'charge.dispute.create';
    $raw = json_encode(['event' => 'charge.dispute.create', 'data' => $payload['data']]);
    $payload['_raw'] = $raw;

    expect(fn () => Tahseel::gateway('paystack')->verifyAndParseWebhook($payload, [], ['Paystack-Signature' => paystackSignatureHeader($raw)]))
        ->toThrow(InvalidWebhookException::class);
});

it('queues a refund and reports it pending until the webhook', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response($this->fixture('paystack/refund-queued.json'), 200),
    ]);

    $result = Tahseel::gateway('paystack')->refund(new RefundRequest(
        transactionId: 'ORDER-1042',
        orderId: 'ORDER-1042',
        amount: Money::of('25000.00', 'NGN'),
        reason: 'customer asked',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('9874521');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.paystack.co/refund'
            && $request['transaction'] === 'ORDER-1042'
            && $request['amount'] === 2500000
            && $request['merchant_note'] === 'customer asked';
    });
});

it('omits the amount for a full refund', function () {
    Http::fake([
        'api.paystack.co/*' => Http::response($this->fixture('paystack/refund-queued.json'), 200),
    ]);

    Tahseel::gateway('paystack')->refund(new RefundRequest(transactionId: 'ORDER-1042'));

    Http::assertSent(fn (Request $request): bool => ! isset($request['amount']));
});

it('needs the transaction reference for a refund', function () {
    expect(fn () => Tahseel::gateway('paystack')->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('25000.00', 'NGN'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
