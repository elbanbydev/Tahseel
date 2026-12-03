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
use Tahseel\Gateways\Stripe\StripeGateway;

function stripeRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'USD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

function stripePayload(string $fixture): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/stripe/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $payload['_raw'] = $raw;

    return $payload;
}

/**
 * The documented recipe, applied straight from docs.stripe.com/webhooks:
 * t and v1 from the header, HMAC-SHA-256 of "{t}.{raw}" with the endpoint
 * secret. The timestamp is fresh so the replay tolerance does not fire.
 */
function stripeSignatureHeader(string $raw, string $secret = 'whsec_test_signing_secret', ?int $timestamp = null): string
{
    $timestamp ??= time();

    return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
}

it('resolves the stripe driver by name', function () {
    expect(Tahseel::gateway('stripe'))->toBeInstanceOf(StripeGateway::class)
        ->and(Tahseel::gateway('stripe')->name())->toBe('stripe');
});

it('creates a checkout session and returns its hosted url', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response($this->fixture('stripe/checkout-session-created.json'), 200),
    ]);

    $session = Tahseel::gateway('stripe')->createPayment(stripeRequest());

    expect($session->gateway)->toBe('stripe')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('cs_test_a11YYufWQzNY63zpQ6QSNRQhkUpVph4WRmzW0zWJO2znZKdVujZ0N0S22u')
        ->and($session->checkoutUrl)->toBe('https://checkout.stripe.com/c/pay/cs_test_a11YYufWQzNY63zpQ6QSNRQhkUpVph4WRmzW0zWJO2znZKdVujZ0N0S22u');

    Http::assertSent(function (Request $request) {
        parse_str($request->body(), $fields);

        return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sk_test_stripe_secret:'))
            && ($fields['mode'] ?? null) === 'payment'
            && ($fields['client_reference_id'] ?? null) === 'ORDER-1042'
            && ($fields['success_url'] ?? null) === 'https://example.test/checkout/done'
            && ($fields['cancel_url'] ?? null) === 'https://example.test/checkout/done'
            && ($fields['customer_email'] ?? null) === 'ahmed@example.com'
            && ($fields['line_items'][0]['price_data']['currency'] ?? null) === 'usd'
            && ($fields['line_items'][0]['price_data']['unit_amount'] ?? null) === '25000'
            && ($fields['line_items'][0]['price_data']['product_data']['name'] ?? null) === 'Pro plan'
            && ($fields['line_items'][0]['quantity'] ?? null) === '1';
    });
});

it('sends minor units, so a fractional amount stays exact', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response($this->fixture('stripe/checkout-session-created.json'), 200),
    ]);

    Tahseel::gateway('stripe')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'USD'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+201070645696'),
    ));

    Http::assertSent(function (Request $request) {
        parse_str($request->body(), $fields);

        return ($fields['line_items'][0]['price_data']['unit_amount'] ?? null) === '1999';
    });
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid currency']], 400),
    ]);

    try {
        Tahseel::gateway('stripe')->createPayment(stripeRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(400)
            ->and($exception->gateway)->toBe('stripe');
    }
});

it('demands a success url', function () {
    config()->set('tahseel.drivers.stripe.success_url', null);

    expect(fn () => Tahseel::gateway('stripe')->createPayment(stripeRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without a secret key', function () {
    config()->set('tahseel.drivers.stripe.secret_key', null);

    expect(fn () => Tahseel::gateway('stripe')->createPayment(stripeRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies the signed payload and normalises a completed session', function () {
    $payload = stripePayload('webhook-session-completed.json');

    $event = Tahseel::gateway('stripe')->verifyAndParseWebhook(
        $payload,
        [],
        ['Stripe-Signature' => stripeSignatureHeader($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('pi_3MtwBwLkdIwHu7ix28a3tqPa')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('USD')
        ->and($event->createdAt)->toBe(date('c', 1680800504));
});

it('rejects a webhook signed over different bytes', function () {
    $payload = stripePayload('webhook-session-completed.json');
    // Re-encode the JSON: same data, different bytes, so the HMAC must fail.
    $payload['_raw'] = json_encode(json_decode($payload['_raw'], true), JSON_PRETTY_PRINT);

    expect(fn () => Tahseel::gateway('stripe')->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => stripeSignatureHeader($payload['_raw'].'tampered')]))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a webhook with a wrong-secret, missing or v0-only signature', function () {
    $gateway = Tahseel::gateway('stripe');
    $payload = stripePayload('webhook-session-completed.json');

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => stripeSignatureHeader($payload['_raw'], 'whsec_wrong_secret')]))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], []))
        ->toThrow(InvalidSignatureException::class);

    // v0 is Stripe's documented test-only scheme; ignoring it is the
    // documented downgrade protection, so a v0-only header never passes.
    $v0 = 't='.time().',v0='.hash_hmac('sha256', time().'.'.$payload['_raw'], 'whsec_test_signing_secret');

    expect(fn () => $gateway->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => $v0]))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a correctly signed but stale webhook as a replay', function () {
    $payload = stripePayload('webhook-session-completed.json');
    $stale = stripeSignatureHeader($payload['_raw'], 'whsec_test_signing_secret', time() - 3600);

    expect(fn () => Tahseel::gateway('stripe')->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => $stale]))
        ->toThrow(InvalidSignatureException::class);
});

it('demands the webhook secret before verifying', function () {
    config()->set('tahseel.drivers.stripe.webhook_secret', null);

    $payload = stripePayload('webhook-session-completed.json');

    expect(fn () => Tahseel::gateway('stripe')->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => stripeSignatureHeader($payload['_raw'])]))
        ->toThrow(ConfigurationException::class);
});

it('maps a refunded charge', function () {
    $payload = stripePayload('webhook-charge-refunded.json');

    $event = Tahseel::gateway('stripe')->verifyAndParseWebhook(
        $payload,
        [],
        ['Stripe-Signature' => stripeSignatureHeader($payload['_raw'])],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('pi_3MtwBwLkdIwHu7ix28a3tqPa')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('USD');
});

it('refuses an event type it does not handle, even correctly signed', function () {
    $raw = '{"id":"evt_x","object":"event","type":"invoice.paid","created":1680800504,"data":{"object":{"id":"in_x","object":"invoice"}}}';
    $payload = json_decode($raw, true);
    $payload['_raw'] = $raw;

    expect(fn () => Tahseel::gateway('stripe')->verifyAndParseWebhook($payload, [], ['Stripe-Signature' => stripeSignatureHeader($raw)]))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds a payment intent fully when no amount is given', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response($this->fixture('stripe/refund-succeeded.json'), 200),
    ]);

    $result = Tahseel::gateway('stripe')->refund(new RefundRequest(
        transactionId: 'pi_3MtwBwLkdIwHu7ix28a3tqPa',
        orderId: 'ORDER-1042',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('re_3MtwBwLkdIwHu7ix28a3tqPa');

    Http::assertSent(function (Request $request) {
        parse_str($request->body(), $fields);

        return $request->url() === 'https://api.stripe.com/v1/refunds'
            && ($fields['payment_intent'] ?? null) === 'pi_3MtwBwLkdIwHu7ix28a3tqPa'
            && ! isset($fields['amount']);
    });
});

it('sends minor units for a partial refund', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response($this->fixture('stripe/refund-succeeded.json'), 200),
    ]);

    Tahseel::gateway('stripe')->refund(new RefundRequest(
        transactionId: 'pi_3MtwBwLkdIwHu7ix28a3tqPa',
        amount: Money::minor(1999, 'USD'),
    ));

    Http::assertSent(function (Request $request) {
        parse_str($request->body(), $fields);

        return str_ends_with($request->url(), '/v1/refunds')
            && ($fields['amount'] ?? null) === '1999';
    });
});

it('needs the payment intent id for a refund', function () {
    expect(fn () => Tahseel::gateway('stripe')->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('250.00', 'USD'))))
        ->toThrow(InvalidPaymentRequestException::class);
});
