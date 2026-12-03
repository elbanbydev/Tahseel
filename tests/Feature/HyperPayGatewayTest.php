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
use Tahseel\Gateways\HyperPay\HyperPayCrypto;
use Tahseel\Gateways\HyperPay\HyperPayGateway;
use Tahseel\Gateways\HyperPay\HyperPayResultCodes;

// IV and tag of the encrypted fixture body, generated with AES-256-GCM under
// the test webhook secret; the independent check is the docs vector below.
const HYPERPAY_FIXTURE_IV = 'FE5516593AF07C182B3B10CD';
const HYPERPAY_FIXTURE_TAG = 'F3268D75490E53C7B8F050EB1D6A4967';

function hyperpayRequest(): PaymentRequest
{
    return new PaymentRequest(
        reference: 'ORDER-1042',
        amount: Money::of('250.00', 'SAR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+966512345678', email: 'ahmed@example.com'),
        description: 'Pro plan',
    );
}

function hyperpayWebhookHeaders(): array
{
    return [
        'X-Initialization-Vector' => [HYPERPAY_FIXTURE_IV],
        'X-Authentication-Tag' => [HYPERPAY_FIXTURE_TAG],
    ];
}

function hyperpayWebhookBody(): string
{
    $hex = file_get_contents(__DIR__.'/../Fixtures/hyperpay/webhook-payment.hex');

    return $hex === false ? '' : trim($hex);
}

it('decrypts the exact vector from the official docs', function () {
    // From the published decryption example: these inputs must decrypt to a
    // PAYMENT envelope. If the recipe drifts, this fails.
    $plain = HyperPayCrypto::decrypt(
        '000102030405060708090a0b0c0d0e0f000102030405060708090a0b0c0d0e0f',
        '000000000000000000000000',
        'CE573FB7A41AB78E743180DC83FF09BD',
        '0A3471C72D9BE49A8520F79C66BBD9A12FF9',
    );

    expect($plain)->toBe('{"type":"PAYMENT"}');
});

it('resolves the hyperpay driver by name', function () {
    expect(Tahseel::gateway('hyperpay'))->toBeInstanceOf(HyperPayGateway::class)
        ->and(Tahseel::gateway('hyperpay')->name())->toBe('hyperpay');
});

it('prepares a checkout and returns the widget url', function () {
    Http::fake([
        'eu-test.oppwa.com/*' => Http::response($this->fixture('hyperpay/checkout-created.json'), 200),
    ]);

    $session = Tahseel::gateway('hyperpay')->createPayment(hyperpayRequest());

    expect($session->gateway)->toBe('hyperpay')
        ->and($session->reference)->toBe('ORDER-1042')
        ->and($session->intentionId)->toBe('8A8294174B7ECB28014B9699220015CA')
        ->and($session->checkoutUrl)->toBe('https://eu-test.oppwa.com/v1/paymentWidgets.js?checkoutId=8A8294174B7ECB28014B9699220015CA');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://eu-test.oppwa.com/v1/checkouts'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-access-token')
            && $request['entityId'] === '8a8294185282b95b01528382b4940245'
            && $request['amount'] === '250.00'
            && $request['currency'] === 'SAR'
            && $request['paymentType'] === 'DB'
            && $request['merchantTransactionId'] === 'ORDER-1042'
            && $request['shopperResultUrl'] === 'https://example.test/checkout/done'
            && $request['customer.givenName'] === 'Ahmed'
            && $request['customer.email'] === 'ahmed@example.com';
    });
});

it('treats a 200 with a failure result code as a gateway failure', function () {
    Http::fake([
        'eu-test.oppwa.com/*' => Http::response(['result' => ['code' => '200.300.404', 'description' => 'invalid or missing parameter']], 200),
    ]);

    expect(fn () => Tahseel::gateway('hyperpay')->createPayment(hyperpayRequest()))
        ->toThrow(GatewayException::class);
});

it('demands a shopper result url', function () {
    config()->set('tahseel.drivers.hyperpay.shopper_result_url', null);

    expect(fn () => Tahseel::gateway('hyperpay')->createPayment(hyperpayRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('refuses to run without credentials', function () {
    config()->set('tahseel.drivers.hyperpay.access_token', null);

    expect(fn () => Tahseel::gateway('hyperpay')->createPayment(hyperpayRequest()))
        ->toThrow(ConfigurationException::class);
});

it('decrypts, verifies and normalises an encrypted payment webhook', function () {
    $event = Tahseel::gateway('hyperpay')->verifyAndParseWebhook(
        ['_raw' => hyperpayWebhookBody()],
        [],
        hyperpayWebhookHeaders(),
    );

    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->isSuccessful())->toBeTrue()
        ->and($event->transactionId)->toBe('8a829449515d198b01517d5601df5584')
        ->and($event->orderId)->toBe('ORDER-1042')
        ->and($event->reference)->toBe('ORDER-1042')
        ->and($event->amount->minor)->toBe(25000)
        ->and($event->amount->currency)->toBe('SAR')
        ->and($event->pan)->toBe('****0007')
        ->and($event->createdAt)->toBe('2026-12-03 14:05:22+0000');
});

it('reads the JSON wrapper shape too', function () {
    $event = Tahseel::gateway('hyperpay')->verifyAndParseWebhook(
        ['encryptedBody' => hyperpayWebhookBody()],
        [],
        hyperpayWebhookHeaders(),
    );

    expect($event->isSuccessful())->toBeTrue();
});

it('rejects a tampered body and missing headers', function () {
    $gateway = Tahseel::gateway('hyperpay');

    $tampered = 'AA'.substr(hyperpayWebhookBody(), 2);

    expect(fn () => $gateway->verifyAndParseWebhook(['_raw' => $tampered], [], hyperpayWebhookHeaders()))
        ->toThrow(InvalidSignatureException::class);

    expect(fn () => $gateway->verifyAndParseWebhook(['_raw' => hyperpayWebhookBody()], [], []))
        ->toThrow(InvalidSignatureException::class);
});

it('classifies the documented result-code families', function () {
    expect(HyperPayResultCodes::status('000.000.000'))->toBe(PaymentStatus::Succeeded)
        ->and(HyperPayResultCodes::status('000.100.110'))->toBe(PaymentStatus::Succeeded)
        ->and(HyperPayResultCodes::status('000.300.000'))->toBe(PaymentStatus::Succeeded)
        ->and(HyperPayResultCodes::status('000.400.000'))->toBe(PaymentStatus::Succeeded)
        ->and(HyperPayResultCodes::status('000.600.000'))->toBe(PaymentStatus::Succeeded)
        ->and(HyperPayResultCodes::status('000.200.000'))->toBe(PaymentStatus::Pending)
        ->and(HyperPayResultCodes::status('100.400.500'))->toBe(PaymentStatus::Pending)
        ->and(HyperPayResultCodes::status('800.400.500'))->toBe(PaymentStatus::Pending)
        ->and(HyperPayResultCodes::status('800.100.100'))->toBe(PaymentStatus::Failed)
        ->and(HyperPayResultCodes::status('100.100.101'))->toBe(PaymentStatus::Failed)
        ->and(HyperPayResultCodes::status(''))->toBe(PaymentStatus::Failed);
});

it('refuses a webhook type it does not handle', function () {
    // Encrypt a REGISTRATION envelope with the test key.
    $key = hex2bin('000102030405060708090a0b0c0d0e0f000102030405060708090a0b0c0d0e0f');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt('{"type":"REGISTRATION","payload":{}}', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    expect(fn () => Tahseel::gateway('hyperpay')->verifyAndParseWebhook(
        ['_raw' => strtoupper(bin2hex($cipher))],
        [],
        ['x-initialization-vector' => strtoupper(bin2hex($iv)), 'x-authentication-tag' => strtoupper(bin2hex($tag))],
    ))->toThrow(InvalidWebhookException::class);
});

it('refunds a payment by its id with the amount required', function () {
    Http::fake([
        'eu-test.oppwa.com/*' => Http::response($this->fixture('hyperpay/refund-created.json'), 200),
    ]);

    $result = Tahseel::gateway('hyperpay')->refund(new RefundRequest(
        transactionId: '8a829449515d198b01517d5601df5584',
        amount: Money::of('250.00', 'SAR'),
        reason: 'customer asked',
    ));

    expect($result->operation)->toBe('refund')
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->transactionId)->toBe('8a82944a53e6a0150153eaf693584262');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://eu-test.oppwa.com/v1/payments/8a829449515d198b01517d5601df5584'
            && $request['paymentType'] === 'RF'
            && $request['amount'] === '250.00'
            && $request['currency'] === 'SAR'
            && $request['entityId'] === '8a8294185282b95b01528382b4940245';
    });
});

it('needs a payment id and an amount for a refund', function () {
    $gateway = Tahseel::gateway('hyperpay');

    expect(fn () => $gateway->refund(new RefundRequest(orderId: 'ORDER-1042', amount: Money::of('250.00', 'SAR'))))
        ->toThrow(InvalidPaymentRequestException::class);

    expect(fn () => $gateway->refund(new RefundRequest(transactionId: 'abc')))
        ->toThrow(InvalidPaymentRequestException::class);
});

it('demands a webhook secret before parsing webhooks', function () {
    config()->set('tahseel.drivers.hyperpay.webhook_secret', null);

    expect(fn () => Tahseel::gateway('hyperpay')->verifyAndParseWebhook(['_raw' => 'AA'], [], []))
        ->toThrow(ConfigurationException::class);
});
