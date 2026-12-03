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
use Tahseel\Gateways\CheckoutCom\CheckoutComGateway;

// Both values are HMAC-SHA-256 of the fixture's exact bytes, computed with an
// independent implementation, not the class under test.
const CKO_APPROVED_SIGNATURE = '4ed0d7a194f3ff3cc9d5ed0a1d223736c28333c04537a2483bf7f2b627611702';
const CKO_REFUNDED_SIGNATURE = 'bda1ba7bb079da43873b218f3ee26971c076d6b598a8cb76baf4363f294f8e76';

function ckoRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

function ckoPayload(string $fixture, string $signature): array
{
    $raw = file_get_contents(__DIR__.'/../Fixtures/checkoutcom/'.$fixture);

    if ($raw === false) {
        throw new RuntimeException('Missing fixture '.$fixture);
    }

    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $payload['_raw'] = $raw;

    return $payload;
}

it('resolves the checkoutcom driver by name', function () {
    expect(Tahseel::gateway('checkoutcom'))->toBeInstanceOf(CheckoutComGateway::class)
        ->and(Tahseel::gateway('checkoutcom')->name())->toBe('checkoutcom');
});

it('creates a hosted payment page and returns its url', function () {
    Http::fake([
        'api.sandbox.checkout.com/*' => Http::response($this->fixture('checkoutcom/hosted-payment-created.json'), 201),
    ]);

    $session = Tahseel::gateway('checkoutcom')->createPayment(ckoRequest());

    expect($session->gateway)->toBe('checkoutcom')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('hpp_xGQc0L6vJ1eOsuDkbWqQa')
        ->and($session->checkoutUrl)->toBe('https://pay.sandbox.checkout.com/page/hpp_xGQc0L6vJ1eOsuDkbWqQa');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.sandbox.checkout.com/hosted-payments'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sk_sbox_test_secret')
            && $request['amount'] === 25000
            && $request['currency'] === 'SAR'
            && $request['reference'] === 'ORDER-1042'
            && $request['customer']['name'] === 'Ahmed Elbanby'
            && $request['customer']['email'] === 'ahmed@example.com'
            && $request['success_url'] === 'https://example.test/checkout/done'
            && $request['failure_url'] === 'https://example.test/checkout/done'
            && $request['description'] === 'Pro plan';
    });
});

it('sends minor units, so a fractional amount stays exact', function () {
    Http::fake([
        'api.sandbox.checkout.com/*' => Http::response($this->fixture('checkoutcom/hosted-payment-created.json'), 201),
    ]);

    Tahseel::gateway('checkoutcom')->createPayment(new PaymentRequest(
        reference: 'ORDER-1043',
        amount: Money::minor(1999, 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === 1999);
});

it('turns a rejection into a GatewayException', function () {
    Http::fake([
        'api.sandbox.checkout.com/*' => Http::response(['error_type' => 'request_invalid', 'error_codes' => ['customer_required']], 422),
    ]);

    try {
        Tahseel::gateway('checkoutcom')->createPayment(ckoRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->gateway)->toBe('checkoutcom');
    }
});

it('demands a success url', function () {
    config()->set('tahseel.drivers.checkoutcom.success_url', null);

    expect(fn () => Tahseel::gateway('checkoutcom')->createPayment(ckoRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without a secret key', function () {
    config()->set('tahseel.drivers.checkoutcom.secret_key', null);

    expect(fn () => Tahseel::gateway('checkoutcom')->createPayment(ckoRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies the raw body and normalises an approved payment', function () {
    $event = Tahseel::gateway('checkoutcom')->verifyAndParseWebhook(
        ckoPayload('webhook-approved.json', CKO_APPROVED_SIGNATURE),
        [],
        ['Cko-Signature' => [CKO_APPROVED_SIGNATURE]],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('pay_mbabizu24mvu3mela5njyhpit4')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('SAR')
        ->and($event->createdAt)->toBe('2026-12-03T14:05:22Z');
});

it('rejects a webhook signed over different bytes', function () {
    $payload = ckoPayload('webhook-approved.json', CKO_APPROVED_SIGNATURE);
    // Re-encode the JSON: same data, different bytes, so the HMAC must fail.
    $payload['_raw'] = json_encode(json_decode($payload['_raw'], true), JSON_PRETTY_PRINT);

    expect(fn () => Tahseel::gateway('checkoutcom')->verifyAndParseWebhook($payload, [], ['cko-signature' => CKO_APPROVED_SIGNATURE]))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a webhook with a bad, missing or absent-raw signature setup', function () {
    $gateway = Tahseel::gateway('checkoutcom');

    expect(fn () => $gateway->verifyAndParseWebhook(ckoPayload('webhook-approved.json', CKO_APPROVED_SIGNATURE), [], ['cko-signature' => str_repeat('0', 64)]))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook(ckoPayload('webhook-approved.json', CKO_APPROVED_SIGNATURE), [], []))
        ->toThrow(InvalidSignatureException::class);

    $noRaw = json_decode(file_get_contents(__DIR__.'/../Fixtures/checkoutcom/webhook-approved.json'), true);

    expect(fn () => $gateway->verifyAndParseWebhook($noRaw, [], ['cko-signature' => CKO_APPROVED_SIGNATURE]))
        ->toThrow(InvalidSignatureException::class);
});

it('maps a refunded event', function () {
    $event = Tahseel::gateway('checkoutcom')->verifyAndParseWebhook(
        ckoPayload('webhook-refunded.json', CKO_REFUNDED_SIGNATURE),
        [],
        ['cko-signature' => CKO_REFUNDED_SIGNATURE],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('pay_mbabizu24mvu3mela5njyhpit4')
        ->and($event->amount->minor)->toBe(25000);
});

it('refuses an event type it does not handle', function () {
    $raw = '{"id":"evt_x","type":"dispute_opened","data":{"id":"pay_x"}}';
    $signature = hash_hmac('sha256', $raw, 'whsk_test_signature_key');
    $payload = json_decode($raw, true);
    $payload['_raw'] = $raw;

    expect(fn () => Tahseel::gateway('checkoutcom')->verifyAndParseWebhook($payload, [], ['cko-signature' => $signature]))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds a payment and reports it pending until the webhook', function () {
    Http::fake([
        'api.sandbox.checkout.com/*' => Http::response($this->fixture('checkoutcom/refund-accepted.json'), 202),
    ]);

    $result = Tahseel::gateway('checkoutcom')->refund(new RefundRequest(
        transactionId: 'pay_mbabizu24mvu3mela5njyhpit4',
        orderId: 'ORDER-1042',
        amount: Money::of('250.00', 'SAR'),
        reason: 'customer asked',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('act_ycnejoghzevupeg3z5dclvhpum');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.sandbox.checkout.com/payments/pay_mbabizu24mvu3mela5njyhpit4/refunds'
            && $request['amount'] === 25000
            && $request['reference'] === 'ORDER-1042';
    });
});

it('omits the amount for a full refund', function () {
    Http::fake([
        'api.sandbox.checkout.com/*' => Http::response($this->fixture('checkoutcom/refund-accepted.json'), 202),
    ]);

    Tahseel::gateway('checkoutcom')->refund(new RefundRequest(transactionId: 'pay_mbabizu24mvu3mela5njyhpit4'));

    Http::assertSent(fn (Request $request): bool => ! isset($request['amount']));
});

it('needs the payment id for a refund', function () {
    expect(fn () => Tahseel::gateway('checkoutcom')->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('250.00', 'SAR'))))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('demands a webhook secret before parsing webhooks', function () {
    config()->set('tahseel.drivers.checkoutcom.webhook_secret', null);

    expect(fn () => Tahseel::gateway('checkoutcom')->verifyAndParseWebhook([], [], []))
        ->toThrow(ConfigurationException::class);
});
