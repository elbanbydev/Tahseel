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
use Tahseel\Gateways\Tap\TapGateway;
use Tahseel\Gateways\Tap\TapSignature;

// Both values come from an independent HMAC-SHA-256 implementation, not from
// the class under test, so a wrong recipe fails loudly here.
const TAP_CHARGE_SIGNATURE = '6952549f85ada091c4ee8ccce2cc05c14af5fca3c4788b2672b62f3d8b88549b';
const TAP_REFUND_SIGNATURE = '368b98469c2dc913a0959467f222a13b4283aab2933b3a39c2f60794e0ed5472';

function tapRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

it('resolves the tap driver by name', function () {
    expect(Tahseel::gateway('tap'))->toBeInstanceOf(TapGateway::class)
        ->and(Tahseel::gateway('tap')->name())->toBe('tap');
});

it('creates a hosted charge and returns its url', function () {
    Http::fake([
        'api.tap.payments/*' => Http::response($this->fixture('tap/charge-created.json'), 200),
    ]);

    $session = Tahseel::gateway('tap')->createPayment(tapRequest());

    expect($session->gateway)->toBe('tap')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('chg_TS05A4120230736x9K22710693')
        ->and($session->checkoutUrl)->toContain('gosell');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.tap.payments/v2/charges'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sk_test_tap_secret')
            && (string) $request['amount'] === '250'
            && $request['currency'] === 'SAR'
            && $request['customer']['first_name'] === 'Ahmed'
            && $request['customer']['email'] === 'ahmed@example.com'
            && $request['customer']['phone']['country_code'] === '966'
            && $request['customer']['phone']['number'] === '512345678'
            && $request['source']['id'] === 'src_all'
            && $request['reference']['transaction'] === 'ORDER-1042'
            && $request['reference']['order'] === 'ORDER-1042'
            && $request['redirect']['url'] === 'https://example.test/checkout/done'
            && $request['post']['url'] === 'https://example.test/tahseel/webhooks/tap'
            && $request['description'] === 'Pro plan';
    });
});

it('turns a Tap rejection into a GatewayException', function () {
    Http::fake([
        'api.tap.payments/*' => Http::response(['errors' => [['code' => '2102', 'description' => 'Invalid API key']]], 400),
    ]);

    try {
        Tahseel::gateway('tap')->createPayment(tapRequest());
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $exception) {
        expect($exception->statusCode)->toBe(400)
            ->and($exception->gateway)->toBe('tap');
    }
});

it('demands a redirect url', function () {
    config()->set('tahseel.drivers.tap.redirect_url', null);

    expect(fn () => Tahseel::gateway('tap')->createPayment(tapRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without a secret key', function () {
    config()->set('tahseel.drivers.tap.secret_key', null);

    expect(fn () => Tahseel::gateway('tap')->createPayment(tapRequest()))
        ->toThrow(ConfigurationException::class);
});

it('verifies and normalises a signed charge webhook', function () {
    $event = Tahseel::gateway('tap')->verifyAndParseWebhook(
        $this->fixture('tap/webhook-charge.json'),
        [],
        ['hashstring' => TAP_CHARGE_SIGNATURE],
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('chg_TS05A4120230736x9K22710693')
        ->and($event->orderId)->toBe('ORDER-1042')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('SAR')
        ->and($event->pan)->toBe('****0007')
        ->and($event->createdAt)->toBe('2023-10-27T07:36:42Z');
});

it('accepts the hashstring header whatever its case or shape', function () {
    $event = Tahseel::gateway('tap')->verifyAndParseWebhook(
        $this->fixture('tap/webhook-charge.json'),
        [],
        ['Hashstring' => [strtoupper(TAP_CHARGE_SIGNATURE)]],
    );

    expect($event->isSuccessful())->toBeTrue();
});

it('rejects a webhook with a bad or missing hashstring', function () {
    $gateway = Tahseel::gateway('tap');

    expect(fn () => $gateway->verifyAndParseWebhook($this->fixture('tap/webhook-charge.json'), [], ['hashstring' => str_repeat('0', 64)]))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook($this->fixture('tap/webhook-charge.json'), [], []))
        ->toThrow(InvalidSignatureException::class);
});

it('rejects a webhook whose signed status was tampered with', function () {
    $payload = $this->fixture('tap/webhook-charge.json');
    $payload['status'] = 'FAILED';

    expect(fn () => Tahseel::gateway('tap')->verifyAndParseWebhook($payload, [], ['hashstring' => TAP_CHARGE_SIGNATURE]))
        ->toThrow(InvalidSignatureException::class);
});

it('refuses a charge status it does not know instead of guessing', function () {
    $payload = $this->fixture('tap/webhook-charge.json');
    $payload['status'] = 'SOMETHING_NEW';

    $signed = hash_hmac('sha256', TapSignature::signedString($payload), 'sk_test_tap_secret');

    expect(fn () => Tahseel::gateway('tap')->verifyAndParseWebhook($payload, [], ['hashstring' => $signed]))
        ->toThrow(InvalidWebhookException::class);
});

it('formats the signed amount with three decimals for KWD', function () {
    $payload = [
        'id' => 'chg_kw123',
        'object' => 'charge',
        'status' => 'CAPTURED',
        'amount' => 250.5,
        'currency' => 'KWD',
        'transaction' => ['created' => '1698392202943'],
    ];

    // The empty gateway and payment references keep their labels, per the docs.
    $signature = 'c23d9dfdf567e75d4cc3c5c09cbf9cc5a0f41f01703f60287cd17eac03ee8e7c';

    $event = Tahseel::gateway('tap')->verifyAndParseWebhook($payload, [], ['hashstring' => $signature]);

    expect($event->isSuccessful())->toBeTrue()
        ->and($event->amount->minor)->toBe(25050)
        ->and($event->amount->currency)->toBe('KWD');
});

it('verifies and normalises a signed refund webhook', function () {
    $event = Tahseel::gateway('tap')->verifyAndParseWebhook(
        $this->fixture('tap/webhook-refund.json'),
        [],
        ['hashstring' => TAP_REFUND_SIGNATURE],
    );

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue()
        ->and($event->transactionId)->toBe('refund-re_TS01A1720241236y4M42101629')
        ->and($event->orderId)->toBe('chg_TS05A4120230736x9K22710693')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->createdAt)->toBe('2023-10-27T09:46:39Z');
});

it('refuses an object type it does not handle', function () {
    $payload = ['object' => 'invoice'];

    expect(fn () => Tahseel::gateway('tap')->verifyAndParseWebhook($payload, [], ['hashstring' => 'irrelevant']))
        ->toThrow(InvalidWebhookException::class);
});

it('refunds a charge and reports the documented status', function () {
    Http::fake([
        'api.tap.payments/*' => Http::response($this->fixture('tap/refund-created.json'), 200),
    ]);

    $result = Tahseel::gateway('tap')->refund(new RefundRequest(
        transactionId: 'chg_TS05A4120230736x9K22710693',
        amount: Money::of('250.00', 'SAR'),
        reason: 'customer changed their mind',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('re_TS01A1720241236y4M42101629');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.tap.payments/v2/refunds'
            && $request['charge_id'] === 'chg_TS05A4120230736x9K22710693'
            && (string) $request['amount'] === '250'
            && $request['currency'] === 'SAR'
            // A free-text reason maps onto Tap's documented enum.
            && $request['reason'] === 'requested_by_customer'
            && $request['post']['url'] === 'https://example.test/tahseel/webhooks/tap';
    });
});

it('needs a charge id and an amount for a refund', function () {
    $gateway = Tahseel::gateway('tap');

    expect(fn () => $gateway->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('250.00', 'SAR'))))
        ->toThrow(InvalidPaymentRequestException::class);

    expect(fn () => $gateway->refund(new RefundRequest(transactionId: 'chg_x')))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('demands a secret key before parsing webhooks', function () {
    config()->set('tahseel.drivers.tap.secret_key', null);

    expect(fn () => Tahseel::gateway('tap')->verifyAndParseWebhook($this->fixture('tap/webhook-charge.json'), [], []))
        ->toThrow(ConfigurationException::class);
});
