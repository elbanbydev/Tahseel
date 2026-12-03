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
use Tahseel\Gateways\Adyen\AdyenGateway;

const ADYEN_TEST_HMAC_KEY = '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056';

function adyenRequest(array $overrides = []): PaymentRequest
{
    return new PaymentRequest(
        reference: $overrides['reference'] ?? 'ORDER-6112',
        amount: Money::of('11.30', 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678', email: 'ahmed@example.com'),
        description: $overrides['description'] ?? 'Order ORDER-6112',
    );
}

/**
 * The documented recipe: colon-join
 * pspReference:originalReference:merchantAccountCode:merchantReference:value:currency:eventCode:success,
 * HMAC-SHA-256 keyed by the HEX-decoded key, base64-encoded.
 */
function adyenSign(array $item, string $key = ADYEN_TEST_HMAC_KEY): array
{
    $payload = implode(':', [
        (string) ($item['pspReference'] ?? ''),
        (string) ($item['originalReference'] ?? ''),
        (string) ($item['merchantAccountCode'] ?? ''),
        (string) ($item['merchantReference'] ?? ''),
        (string) ($item['amount']['value'] ?? ''),
        (string) ($item['amount']['currency'] ?? ''),
        (string) ($item['eventCode'] ?? ''),
        (string) ($item['success'] ?? ''),
    ]);

    $item['additionalData'] = array_merge(
        is_array($item['additionalData'] ?? null) ? $item['additionalData'] : [],
        ['hmacSignature' => base64_encode(hash_hmac('sha256', $payload, hex2bin($key), true))],
    );

    return $item;
}

function adyenNotification(array $item): array
{
    return ['live' => 'false', 'notificationItems' => [['NotificationRequestItem' => $item]]];
}

it('resolves the adyen driver by name', function () {
    expect(Tahseel::gateway('adyen'))->toBeInstanceOf(AdyenGateway::class)
        ->and(Tahseel::gateway('adyen')->name())->toBe('adyen');
});

it('creates a session and returns the hosted checkout url', function () {
    Http::fake([
        'checkout-test.adyen.com/*' => Http::response($this->fixture('adyen/session-created.json'), 200),
    ]);

    $session = Tahseel::gateway('adyen')->createPayment(adyenRequest());

    expect($session->gateway)->toBe('adyen')
        ->and($session->reference)->toBe('ORDER-6112')
        ->and($session->intentionId)->toBe('CS1234567890ABCDEF')
        ->and($session->checkoutUrl)->toBe('https://test.checkout.adyen.com/sessions/CS1234567890ABCDEF/redirect');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://checkout-test.adyen.com/v71/sessions'
            && $request->method() === 'POST'
            && $request->hasHeader('X-API-Key', 'test_adyen_api_key')
            && $request->hasHeader('Idempotency-Key')
            && $request['amount']['value'] === 1130
            && $request['amount']['currency'] === 'EUR'
            && $request['merchantAccount'] === 'TestMerchantECOM'
            && $request['reference'] === 'ORDER-6112'
            && $request['returnUrl'] === 'https://example.test/checkout/done';
    });
});

it('sends minor units, the documented convention', function () {
    Http::fake([
        'checkout-test.adyen.com/*' => Http::response($this->fixture('adyen/session-created.json'), 200),
    ]);

    Tahseel::gateway('adyen')->createPayment(new PaymentRequest(
        reference: 'ORDER-6113',
        amount: Money::of('199.99', 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678'),
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount']['value'] === 19999);
});

it('demands a return url', function () {
    config()->set('tahseel.drivers.adyen.return_url', null);

    Tahseel::gateway('adyen')->createPayment(new PaymentRequest(
        reference: 'ORDER-6114',
        amount: Money::of('10', 'EUR'),
        customer: new Customer(firstName: 'Ahmed', lastName: 'Elbanby', phone: '+31612345678'),
    ));
})->throws(InvalidPaymentRequestException::class);

it('demands an api key and a merchant account', function () {
    config()->set('tahseel.drivers.adyen.api_key', null);

    Tahseel::gateway('adyen')->createPayment(adyenRequest());
})->throws(ConfigurationException::class);

it('verifies the official docs test vector', function () {
    // From https://docs.adyen.com/development-resources/webhooks/verify-hmac-signatures
    $item = [
        'additionalData' => ['hmacSignature' => 'coqCmt/IZ4E3CzPvMY8zTjQVL5hYJUiBRg8UU+iCWo0='],
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'pspReference' => '7914073381342284',
        'eventCode' => 'AUTHORISATION',
        'eventDate' => '2019-05-06T17:15:34.121+02:00',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'TestPayment-1407325143704',
        'paymentMethod' => 'visa',
        'success' => 'true',
    ];

    $event = Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification($item));

    expect($event->gateway)->toBe('adyen')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->success)->toBeTrue()
        ->and($event->transactionId)->toBe('7914073381342284')
        ->and($event->reference)->toBe('TestPayment-1407325143704')
        ->and($event->amount->toMinor())->toBe(1130)
        ->and($event->amount->currency)->toBe('EUR');
});

it('maps a failed authorisation to failed', function () {
    $item = adyenSign([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'AUTHORISATION',
        'success' => 'false',
    ]);

    $event = Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification($item));

    expect($event->status)->toBe(PaymentStatus::Failed)
        ->and($event->success)->toBeFalse();
});

it('maps a refund webhook to refunded', function () {
    $item = adyenSign([
        'pspReference' => '8814073381342285',
        'originalReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'REFUND',
        'success' => 'true',
    ]);

    $event = Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification($item));

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->refunded)->toBeTrue();
});

it('rejects a tampered notification', function () {
    $item = adyenSign([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'AUTHORISATION',
        'success' => 'true',
    ]);

    // An attacker bumps the amount after signing.
    $item['amount']['value'] = 99;

    Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification($item));
})->throws(InvalidSignatureException::class);

it('rejects a notification without the hmacSignature', function () {
    Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'AUTHORISATION',
        'success' => 'true',
    ]));
})->throws(InvalidSignatureException::class);

it('rejects an unknown event code even when well signed', function () {
    $item = adyenSign([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'PAYOUT_THIRD_PARTY',
        'success' => 'true',
    ]);

    Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification($item));
})->throws(InvalidWebhookException::class);

it('rejects a malformed notification', function () {
    Tahseel::gateway('adyen')->verifyAndParseWebhook(['live' => 'false']);
})->throws(GatewayException::class);

it('verifies every item in a batch before parsing any', function () {
    $good = adyenSign([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'AUTHORISATION',
        'success' => 'true',
    ]);

    $bad = $good;
    $bad['pspReference'] = '9999999999999999';

    Tahseel::gateway('adyen')->verifyAndParseWebhook([
        'live' => 'false',
        'notificationItems' => [
            ['NotificationRequestItem' => $good],
            ['NotificationRequestItem' => $bad],
        ],
    ]);
})->throws(InvalidSignatureException::class);

it('demands an hmac key for webhooks', function () {
    config()->set('tahseel.drivers.adyen.hmac_key', null);

    Tahseel::gateway('adyen')->verifyAndParseWebhook(adyenNotification(adyenSign([
        'pspReference' => '7914073381342284',
        'merchantAccountCode' => 'TestMerchant',
        'merchantReference' => 'ORDER-6112',
        'amount' => ['value' => 1130, 'currency' => 'EUR'],
        'eventCode' => 'AUTHORISATION',
        'success' => 'true',
    ])));
})->throws(ConfigurationException::class);

it('acknowledges a refund as pending until the webhook settles it', function () {
    Http::fake([
        'checkout-test.adyen.com/*' => Http::response($this->fixture('adyen/refund-received.json'), 200),
    ]);

    $result = Tahseel::gateway('adyen')->refund(new RefundRequest(
        transactionId: '7914073381342284',
        amount: Money::of('11.30', 'EUR'),
        orderId: 'ORDER-6112',
    ));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->transactionId)->toBe('8814073381342285');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://checkout-test.adyen.com/v71/payments/7914073381342284/refunds'
        && $request->hasHeader('Idempotency-Key')
        && $request['merchantAccount'] === 'TestMerchantECOM'
        && $request['amount']['value'] === 1130
        && $request['amount']['currency'] === 'EUR');
});

it('demands an explicit amount for a refund', function () {
    Tahseel::gateway('adyen')->refund(new RefundRequest(transactionId: '7914073381342284'));
})->throws(InvalidPaymentRequestException::class);

it('demands a transaction id for a refund', function () {
    Tahseel::gateway('adyen')->refund(new RefundRequest(transactionId: null, amount: Money::of('1', 'EUR')));
})->throws(InvalidPaymentRequestException::class);
